import os
import json
import asyncio
import logging
import time
import uuid
import datetime
from typing import Dict, List, Optional, Tuple
from dataclasses import dataclass, field, asdict

import redis.asyncio as aioredis
from sqlalchemy import func

from .database import SessionLocal
from .models import Vacancy, VacancyStatusHistory, AppSetting, ApprovedCV, VacancyCVAnalysis, ExchangeRate, STATUS_NOT_CONTACTED, ProcessingQueueItem
from .schemas import VacancyResponse, TaskInfo, QueueStatusResponse, ProcessingLinkInfo, QueueLinksResponse
from .scraper import extract_job_id, normalize_url
from .scraper import scrape_job
from .parsers.types import is_closed_bogus_title
from .parsers import registry as parser_registry
from .llm import (
    analyze_vacancy_with_llm,
    get_setting_or_env,
    evaluate_vacancy_compatibility_with_llm,
    adapt_cv_for_vacancy_with_llm,
    extract_vacancy_requirements_with_llm,
    parse_cv_qualifications_with_llm,
    match_structured_profiles_with_llm,
)
from .mercure import (
    publish_mercure_event,
    EVENT_VACANCY_CREATED,
    EVENT_VACANCY_UPDATED,
    EVENT_TASK_FAILED,
    EVENT_QUEUE_UPDATED,
    EVENT_QUEUE_STATE,
    MSG_VACANCY_CREATED,
    MSG_VACANCY_UPDATED,
    MSG_TASK_FAILED,
    MSG_QUEUE_UPDATED,
    ERR_SCRAPE_FAILED,
    ERR_AI_ANALYSIS_FAILED,
)

logger = logging.getLogger("linkedin_tracker.queue")

SCRAPE_QUEUE_KEY = "linkedin:scrape_queue"
AI_QUEUE_KEY = "linkedin:ai_queue"
RATES_QUEUE_KEY = "linkedin:rates_queue"
SCRAPE_PROCESSING_SET = "linkedin:processing:scrape"
AI_PROCESSING_SET = "linkedin:processing:ai"
RATES_PROCESSING_SET = "linkedin:processing:rates"
RATE_TASK_KEY_PREFIX = "linkedin:rate_task:"
RECENT_LIST = "linkedin:recent"
STATS_KEY = "linkedin:stats"
TASK_KEY_PREFIX = "linkedin:task:"
SCRAPE_PAYLOAD_KEY_PREFIX = "linkedin:scrape_payload:"
TASK_TTL = 86400 * 7  # 7 days
RETRY_ZSET = "linkedin:retry_zset"  # task_id -> unix time when it may be retried
AI_RETRY_ZSET = "linkedin:ai_retry_zset"  # task_id -> unix time when AI stage may be retried
MAX_TASK_ATTEMPTS = int(os.getenv("TASK_MAX_ATTEMPTS", "4"))  # total tries incl. the first one
RETRY_BASE_DELAY = int(os.getenv("TASK_RETRY_BASE_DELAY", "30"))  # seconds; doubles each attempt (30, 60, 120...)


def sync_db_queue_item(
    task_id: str,
    status: str,
    stage: str,
    attempts: Optional[int],
    error: Optional[str],
    vacancy_id: Optional[int],
) -> None:
    try:
        with SessionLocal() as db:
            item = db.query(ProcessingQueueItem).filter(ProcessingQueueItem.task_id == task_id).first()
            if item:
                item.status = status
                item.stage = stage
                if attempts is not None:
                    item.attempts = attempts
                if error is not None:
                    item.error = error
                if vacancy_id is not None:
                    item.vacancy_id = vacancy_id
                item.updated_at = datetime.datetime.utcnow()
                db.commit()
                item_user_id = item.user_id
            else:
                item_user_id = None
    except Exception as e:
        logger.warning(f"Error syncing queue item {task_id} in DB: {e}")
        return
    if item_user_id is not None:
        schedule_queue_state_publish(item_user_id)


_queue_state_publish_tasks: set = set()
_queue_state_pending_users: set = set()


def schedule_queue_state_publish(user_id: int) -> None:
    """Publish the user's full queue snapshot to Mercure from sync code running inside the event loop."""
    try:
        loop = asyncio.get_running_loop()
    except RuntimeError:
        logger.warning(f"No running event loop; queue_state for user {user_id} not published")
        return
    if user_id in _queue_state_pending_users:
        return
    _queue_state_pending_users.add(user_id)

    async def _publish_for_user():
        try:
            await queue_manager.publish_queue_state(user_id)
        finally:
            _queue_state_pending_users.discard(user_id)

    publish_task = loop.create_task(_publish_for_user())
    _queue_state_publish_tasks.add(publish_task)
    publish_task.add_done_callback(_queue_state_publish_tasks.discard)



@dataclass
class JobTask:
    task_id: str
    url: str
    default_tags: List[str]
    batch_id: str
    status: str = "pending"  # pending, processing, completed, failed
    stage: str = "scraping"  # scraping, ai_analysis, completed, failed
    created_at: float = field(default_factory=time.time)
    updated_at: float = field(default_factory=time.time)
    vacancy_id: Optional[int] = None
    user_id: Optional[int] = None
    title: Optional[str] = None
    company: Optional[str] = None
    error: Optional[str] = None
    attempts: int = 0
    next_retry_at: Optional[float] = None
    force_cv_scoring: bool = False

    def to_dict(self) -> dict:
        return asdict(self)

    @classmethod
    def from_dict(cls, data: dict) -> "JobTask":
        return cls(
            task_id=data["task_id"],
            url=data["url"],
            default_tags=data.get("default_tags", []),
            batch_id=data.get("batch_id", ""),
            status=data.get("status", "pending"),
            stage=data.get("stage", "scraping"),
            created_at=data.get("created_at", time.time()),
            updated_at=data.get("updated_at", time.time()),
            vacancy_id=data.get("vacancy_id"),
            user_id=data.get("user_id"),
            title=data.get("title"),
            company=data.get("company"),
            error=data.get("error"),
            attempts=data.get("attempts", 0),
            next_retry_at=data.get("next_retry_at"),
            force_cv_scoring=bool(data.get("force_cv_scoring", False)),
        )

    def to_info(self) -> TaskInfo:
        return TaskInfo(
            task_id=self.task_id,
            url=self.url,
            status=self.status,
            stage=self.stage,
            created_at=self.created_at,
            vacancy_id=self.vacancy_id,
            user_id=self.user_id,
            title=self.title,
            company=self.company,
            error=self.error,
        )


class RedisQueueManager:
    def __init__(self, broker_url: Optional[str] = None, scrape_concurrency: int = 1, ai_concurrency: int = 1):
        self.broker_url = broker_url or os.getenv("BROKER_URL", "redis://host.docker.internal:6379/0")
        if "host.docker.internal" in self.broker_url and not os.path.exists("/.dockerenv"):
            import socket
            try:
                socket.gethostbyname("host.docker.internal")
            except socket.gaierror:
                self.broker_url = self.broker_url.replace("host.docker.internal", "localhost")
        self.scrape_concurrency = scrape_concurrency
        self.ai_concurrency = ai_concurrency
        self.redis: Optional[aioredis.Redis] = None
        self._worker_tasks: List[asyncio.Task] = []
        self._running: bool = False

    async def get_task(self, task_id: str, user_id: Optional[int] = None) -> Optional[JobTask]:
        """Fetch a specific task by task_id and optionally check user_id."""
        if not self.redis:
            return None
        raw = await self.redis.get(f"{TASK_KEY_PREFIX}{task_id}")
        if not raw:
            return None
        try:
            task = JobTask.from_dict(json.loads(raw))
            if user_id is not None and task.user_id != user_id:
                return None
            return task
        except Exception as e:
            logger.warning(f"Error decoding task JSON for {task_id}: {e}")
            return None

    async def start(self):
        """Connect to Redis broker and start background workers for Scraping and AI."""
        if self._running:
            return

        if not self.broker_url:
            raise RuntimeError("BROKER_URL is not set. Redis message broker is required.")

        logger.info(f"Connecting to Redis broker at {self.broker_url}...")
        self.redis = aioredis.from_url(
            self.broker_url,
            decode_responses=True,
            socket_timeout=5.0,
            socket_connect_timeout=5.0,
        )
        await self.redis.ping()
        # Restore indexes for tasks queued by a previous application version.
        for task in await self.get_active_tasks():
            if task.user_id:
                await self.redis.sadd(f"linkedin:active:user:{task.user_id}", task.task_id)
                await self.redis.expire(f"linkedin:active:user:{task.user_id}", TASK_TTL)
        logger.info("Successfully connected to Redis message broker.")

        self._running = True

        # Launch Scrape workers (Stage 1)
        for i in range(self.scrape_concurrency):
            t = asyncio.create_task(self._scrape_worker_loop(i), name=f"scrape-worker-{i}")
            self._worker_tasks.append(t)

        # Launch AI workers (Stage 2)
        for i in range(self.ai_concurrency):
            t = asyncio.create_task(self._ai_worker_loop(i), name=f"ai-worker-{i}")
            self._worker_tasks.append(t)

        # Launch Exchange Rate worker
        self._worker_tasks.append(
            asyncio.create_task(self._rate_worker_loop(), name="rate-worker")
        )

        # Promotes tasks whose retry delay has elapsed back into the scrape queue
        self._worker_tasks.append(
            asyncio.create_task(self._retry_promoter_loop(), name="retry-promoter")
        )

        logger.info(
            f"RedisQueueManager started with {self.scrape_concurrency} scrape worker(s) "
            f"and {self.ai_concurrency} AI worker(s)"
        )

    async def stop(self):
        """Gracefully stop all workers and close Redis connection."""
        self._running = False
        for worker_t in self._worker_tasks:
            worker_t.cancel()
        if self._worker_tasks:
            await asyncio.gather(*self._worker_tasks, return_exceptions=True)
            self._worker_tasks.clear()

        if self.redis:
            await self.redis.aclose()
            self.redis = None
        logger.info("RedisQueueManager stopped")

    async def enqueue(
        self,
        urls: List[str],
        default_tags: List[str],
        vacancy_ids: Optional[List[int]],
        user_id: Optional[int],
        force_cv_scoring: bool,
    ) -> Tuple[str, List[JobTask]]:
        """Add URLs to Stage 1 (Scraping) queue in Redis. Returns (batch_id, list_of_tasks)."""
        if not self.redis:
            raise RuntimeError("Redis broker is not connected")

        batch_id = uuid.uuid4().hex[:8]
        new_tasks = []

        already_active_urls = set()
        if user_id is not None:
            try:
                with SessionLocal() as db:
                    active_db_items = db.query(ProcessingQueueItem.normalized_url).filter(
                        ProcessingQueueItem.user_id == user_id,
                        ProcessingQueueItem.status.in_(["pending", "processing"]),
                    ).all()
                    already_active_urls = {r[0] for r in active_db_items}
            except Exception as e:
                logger.warning(f"Error querying active queue items for user {user_id}: {e}")

        async with self.redis.pipeline(transaction=True) as pipe:
            for i, url in enumerate(urls):
                clean_url = normalize_url(url.strip()) if url else ""
                if not clean_url or clean_url in already_active_urls:
                    continue
                already_active_urls.add(clean_url)

                task_id = uuid.uuid4().hex[:8]
                v_id = vacancy_ids[i] if vacancy_ids and i < len(vacancy_ids) else None
                task = JobTask(
                    task_id=task_id,
                    url=clean_url,
                    default_tags=list(default_tags),
                    batch_id=batch_id,
                    status="pending",
                    stage="queued",
                    vacancy_id=v_id,
                    user_id=user_id,
                    force_cv_scoring=force_cv_scoring,
                )
                new_tasks.append(task)

                # Store task definition
                pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                # Enqueue into scrape queue (Stage 1)
                pipe.rpush(SCRAPE_QUEUE_KEY, task_id)
                pipe.sadd(f"linkedin:active:user:{user_id}", task_id)
                pipe.expire(f"linkedin:active:user:{user_id}", TASK_TTL)
                # Add to recent list
                pipe.lpush(RECENT_LIST, task_id)
                pipe.ltrim(RECENT_LIST, 0, 99)
                pipe.lpush(f"{RECENT_LIST}:{user_id}", task_id)
                pipe.ltrim(f"{RECENT_LIST}:{user_id}", 0, 99)
                pipe.expire(f"{RECENT_LIST}:{user_id}", TASK_TTL)

            await pipe.execute()

        if new_tasks and user_id is not None:
            try:
                with SessionLocal() as db:
                    now = datetime.datetime.utcnow()
                    for t in new_tasks:
                        db_item = ProcessingQueueItem(
                            task_id=t.task_id,
                            user_id=user_id,
                            url=t.url,
                            normalized_url=t.url,
                            status="pending",
                            stage="queued",
                            attempts=0,
                            max_attempts=MAX_TASK_ATTEMPTS,
                            error=None,
                            vacancy_id=t.vacancy_id,
                            created_at=now,
                            updated_at=now,
                        )
                        db.add(db_item)
                    db.commit()
            except Exception as e:
                logger.error(f"Error persisting ProcessingQueueItems to DB: {e}")


        total_remaining = await self._calculate_total_remaining(user_id=user_id)

        # Notify Mercure about newly enqueued items (user topic and global topic)
        mercure_topic = f"vacancies:{user_id}" if user_id else "vacancies"
        await publish_mercure_event(
                event_type=EVENT_QUEUE_UPDATED,
                data={
                    "message_code": MSG_QUEUE_UPDATED,
                    "batch_id": batch_id,
                    "queued_count": len(new_tasks),
                    "total_remaining": total_remaining,
                },
                topic=mercure_topic,
            )
        if user_id:
            await self.publish_queue_state(user_id)

        logger.info(
            f"Enqueued {len(new_tasks)} URLs in batch {batch_id} for user {user_id} into Scrape Queue. "
            f"Total remaining tasks: {total_remaining}"
        )
        return batch_id, new_tasks

    async def enqueue_ai(
        self,
        vacancy_id: int,
        user_id: Optional[int] = None,
        title: Optional[str] = None,
        company: Optional[str] = None,
        url: Optional[str] = None,
    ) -> Optional[JobTask]:
        """Enqueue an existing vacancy directly into Stage 2 (AI queue) for scoring and summarization."""
        if not self.redis:
            return None

        task_id = uuid.uuid4().hex[:8]
        batch_id = uuid.uuid4().hex[:8]
        task = JobTask(
            task_id=task_id,
            batch_id=batch_id,
            url=url or "",
            default_tags=[],
            vacancy_id=vacancy_id,
            user_id=user_id,
            title=title or "Untitled",
            company=company or "Unknown",
            status="pending",
            stage="ai_analysis",
            created_at=time.time(),
            updated_at=time.time(),
        )

        async with self.redis.pipeline(transaction=True) as pipe:
            pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
            pipe.rpush(AI_QUEUE_KEY, task_id)
            if user_id:
                pipe.sadd(f"linkedin:active:user:{user_id}", task_id)
                pipe.expire(f"linkedin:active:user:{user_id}", TASK_TTL)
                pipe.lpush(f"{RECENT_LIST}:{user_id}", task_id)
                pipe.ltrim(f"{RECENT_LIST}:{user_id}", 0, 99)
                pipe.expire(f"{RECENT_LIST}:{user_id}", TASK_TTL)
            pipe.lpush(RECENT_LIST, task_id)
            pipe.ltrim(RECENT_LIST, 0, 99)
            await pipe.execute()

        total_remaining = await self._calculate_total_remaining(user_id=user_id)
        if user_id:
            try:
                with SessionLocal() as db:
                    now = datetime.datetime.utcnow()
                    db_item = ProcessingQueueItem(
                        task_id=task_id,
                        user_id=user_id,
                        url=url or f"vacancy://{vacancy_id}",
                        normalized_url=url or f"vacancy://{vacancy_id}",
                        status="pending",
                        stage="ai_analysis",
                        attempts=0,
                        max_attempts=MAX_TASK_ATTEMPTS,
                        error=None,
                        vacancy_id=vacancy_id,
                        created_at=now,
                        updated_at=now,
                    )
                    db.add(db_item)
                    db.commit()
            except Exception as e:
                logger.error(f"Error persisting AI task {task_id} ProcessingQueueItem: {e}")

        mercure_topic = f"vacancies:{user_id}" if user_id else "vacancies"
        await publish_mercure_event(
            event_type=EVENT_QUEUE_UPDATED,
            data={
                "message_code": MSG_QUEUE_UPDATED,
                "batch_id": batch_id,
                "task_id": task_id,
                "vacancy_id": vacancy_id,
                "queued_count": 1,
                "total_remaining": total_remaining,
            },
            topic=mercure_topic,
        )
        if user_id:
            await self.publish_queue_state(user_id)

        logger.info(f"Enqueued vacancy #{vacancy_id} (user {user_id}) directly into AI Queue (task {task_id})")
        return task

    async def enqueue_extension_task(
        self,
        url: str,
        user_id: int,
        html: Optional[str] = None,
        scraped_data: Optional[dict] = None,
        default_tags: Optional[List[str]] = None,
    ) -> JobTask:
        """Enqueue an extension task asynchronously into Stage 1 (scrape queue).

        Payload (html or pre-scraped fields) is cached in Redis so the background
        worker processes parsing and card creation asynchronously.
        """
        if not self.redis:
            raise RuntimeError("Redis connection is unavailable")

        task_id = uuid.uuid4().hex[:8]
        batch_id = uuid.uuid4().hex[:8]
        task = JobTask(
            task_id=task_id,
            url=url,
            default_tags=list(default_tags or []),
            batch_id=batch_id,
            status="pending",
            stage="queued",
            user_id=user_id,
        )

        async with self.redis.pipeline(transaction=True) as pipe:
            pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
            if html or scraped_data:
                payload = {}
                if html:
                    payload["html"] = html
                if scraped_data:
                    payload["scraped"] = scraped_data
                pipe.set(f"{SCRAPE_PAYLOAD_KEY_PREFIX}{task_id}", json.dumps(payload), ex=TASK_TTL)

            pipe.rpush(SCRAPE_QUEUE_KEY, task_id)
            pipe.sadd(f"linkedin:active:user:{user_id}", task_id)
            pipe.expire(f"linkedin:active:user:{user_id}", TASK_TTL)
            pipe.lpush(RECENT_LIST, task_id)
            pipe.ltrim(RECENT_LIST, 0, 99)
            pipe.lpush(f"{RECENT_LIST}:{user_id}", task_id)
            pipe.ltrim(f"{RECENT_LIST}:{user_id}", 0, 99)
            pipe.expire(f"{RECENT_LIST}:{user_id}", TASK_TTL)
            await pipe.execute()

        try:
            with SessionLocal() as db:
                now = datetime.datetime.utcnow()
                db_item = ProcessingQueueItem(
                    task_id=task_id,
                    user_id=user_id,
                    url=url,
                    normalized_url=url,
                    status="pending",
                    stage="queued",
                    attempts=0,
                    max_attempts=MAX_TASK_ATTEMPTS,
                    error=None,
                    created_at=now,
                    updated_at=now,
                )
                db.add(db_item)
                db.commit()
        except Exception as e:
            logger.error(f"Error persisting ProcessingQueueItem for extension task {task_id}: {e}")

        total_remaining = await self._calculate_total_remaining(user_id=user_id)
        mercure_topic = f"vacancies:{user_id}"
        await publish_mercure_event(
            event_type=EVENT_QUEUE_UPDATED,
            data={
                "message_code": MSG_QUEUE_UPDATED,
                "batch_id": batch_id,
                "task_id": task_id,
                "queued_count": 1,
                "total_remaining": total_remaining,
            },
            topic=mercure_topic,
        )
        await self.publish_queue_state(user_id)

        logger.info(
            f"Enqueued extension task {task_id} for {url} (user {user_id}). "
            f"Total remaining tasks: {total_remaining}"
        )
        return task

    async def enqueue_cv_parsing(self, user_id: int) -> Optional[JobTask]:
        """Enqueue an isolated task to parse and structure user's approved CV."""
        if not self.redis:
            return None

        task_id = uuid.uuid4().hex[:8]
        batch_id = uuid.uuid4().hex[:8]
        task = JobTask(
            task_id=task_id,
            url=f"cv://user/{user_id}",
            default_tags=[],
            batch_id=batch_id,
            status="pending",
            stage="cv_parsing",
            user_id=user_id,
            title="CV Structured Profile Extraction",
        )

        async with self.redis.pipeline(transaction=True) as pipe:
            pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
            pipe.rpush(AI_QUEUE_KEY, task_id)
            pipe.sadd(f"linkedin:active:user:{user_id}", task_id)
            pipe.expire(f"linkedin:active:user:{user_id}", TASK_TTL)
            pipe.lpush(RECENT_LIST, task_id)
            pipe.ltrim(RECENT_LIST, 0, 99)
            pipe.lpush(f"{RECENT_LIST}:{user_id}", task_id)
            pipe.ltrim(f"{RECENT_LIST}:{user_id}", 0, 99)
            pipe.expire(f"{RECENT_LIST}:{user_id}", TASK_TTL)
            await pipe.execute()

        try:
            with SessionLocal() as db:
                now = datetime.datetime.utcnow()
                db_item = ProcessingQueueItem(
                    task_id=task_id,
                    user_id=user_id,
                    url=task.url,
                    normalized_url=task.url,
                    status="pending",
                    stage="cv_parsing",
                    attempts=0,
                    max_attempts=MAX_TASK_ATTEMPTS,
                    error=None,
                    created_at=now,
                    updated_at=now,
                )
                db.add(db_item)
                db.commit()
        except Exception as e:
            logger.error(f"Error persisting cv_parsing ProcessingQueueItem: {e}")

        total_remaining = await self._calculate_total_remaining(user_id=user_id)
        mercure_topic = f"vacancies:{user_id}"
        await publish_mercure_event(
            event_type=EVENT_QUEUE_UPDATED,
            data={
                "message_code": MSG_QUEUE_UPDATED,
                "batch_id": batch_id,
                "queued_count": 1,
                "total_remaining": total_remaining,
            },
            topic=mercure_topic,
        )
        await self.publish_queue_state(user_id)
        return task

    async def enqueue_cv_scoring(
        self,
        vacancies: List[Vacancy],
        user_id: int,
        force: bool = False,
    ) -> Tuple[str, List[JobTask]]:
        """Enqueue CV compatibility scoring tasks into Stage 2 (AI) queue for each vacancy."""
        batch_id = uuid.uuid4().hex[:8]
        new_tasks: List[JobTask] = []

        if not self.redis or not vacancies:
            return batch_id, new_tasks

        already_pending_vacancy_ids = set()
        if not force:
            try:
                with SessionLocal() as db:
                    pending_items = db.query(ProcessingQueueItem.vacancy_id).filter(
                        ProcessingQueueItem.user_id == user_id,
                        ProcessingQueueItem.stage == "cv_scoring",
                        ProcessingQueueItem.status == "pending",
                        ProcessingQueueItem.vacancy_id.isnot(None),
                    ).all()
                    already_pending_vacancy_ids = {r[0] for r in pending_items}
            except Exception as e:
                logger.warning(f"Error querying pending cv_scoring items for user {user_id}: {e}")

        async with self.redis.pipeline(transaction=True) as pipe:
            for v in vacancies:
                if not force and v.id in already_pending_vacancy_ids:
                    continue
                already_pending_vacancy_ids.add(v.id)

                clean_url = normalize_url(v.url.strip()) if (v.url and v.url.strip()) else f"vacancy://{v.id}"
                task_id = uuid.uuid4().hex[:8]
                task = JobTask(
                    task_id=task_id,
                    url=clean_url,
                    default_tags=[],
                    batch_id=batch_id,
                    status="pending",
                    stage="cv_scoring",
                    vacancy_id=v.id,
                    user_id=user_id,
                    title=v.title,
                    company=v.company,
                    force_cv_scoring=force,
                )
                new_tasks.append(task)

                pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                pipe.rpush(AI_QUEUE_KEY, task_id)
                pipe.sadd(f"linkedin:active:user:{user_id}", task_id)
                pipe.expire(f"linkedin:active:user:{user_id}", TASK_TTL)
                pipe.lpush(RECENT_LIST, task_id)
                pipe.ltrim(RECENT_LIST, 0, 99)
                pipe.lpush(f"{RECENT_LIST}:{user_id}", task_id)
                pipe.ltrim(f"{RECENT_LIST}:{user_id}", 0, 99)
                pipe.expire(f"{RECENT_LIST}:{user_id}", TASK_TTL)

            await pipe.execute()

        if new_tasks:
            try:
                with SessionLocal() as db:
                    now = datetime.datetime.utcnow()
                    for t in new_tasks:
                        db_item = ProcessingQueueItem(
                            task_id=t.task_id,
                            user_id=user_id,
                            url=t.url,
                            normalized_url=t.url,
                            status="pending",
                            stage="cv_scoring",
                            attempts=0,
                            max_attempts=MAX_TASK_ATTEMPTS,
                            error=None,
                            vacancy_id=t.vacancy_id,
                            created_at=now,
                            updated_at=now,
                        )
                        db.add(db_item)
                    db.commit()
            except Exception as e:
                logger.error(f"Error persisting CV scoring ProcessingQueueItems to DB: {e}")

        total_remaining = await self._calculate_total_remaining(user_id=user_id)
        mercure_topic = f"vacancies:{user_id}"
        await publish_mercure_event(
            event_type=EVENT_QUEUE_UPDATED,
            data={
                "message_code": MSG_QUEUE_UPDATED,
                "batch_id": batch_id,
                "queued_count": len(new_tasks),
                "total_remaining": total_remaining,
            },
            topic=mercure_topic,
        )
        await self.publish_queue_state(user_id)

        logger.info(
            f"Enqueued {len(new_tasks)} CV scoring tasks in batch {batch_id} for user {user_id}. "
            f"Total remaining tasks: {total_remaining}"
        )
        return batch_id, new_tasks

    async def _calculate_total_remaining(self, user_id: Optional[int] = None) -> int:
        if not self.redis:
            return 0
        tasks = await self.get_active_tasks(user_id=user_id)
        return len(tasks)

    async def get_status(self, user_id: Optional[int] = None) -> QueueStatusResponse:
        """Query Redis for queue status of both stages and recent task info."""
        if not self.redis:
            return QueueStatusResponse(
                pending=0, processing=0, total_remaining=0, completed=0, failed=0, recent_tasks=[]
            )

        active_tasks = await self.get_active_tasks(user_id=user_id)
        
        p_scrape = sum(1 for t in active_tasks if t.stage in ("queued", "scraping") and t.status == "pending")
        p_ai = sum(1 for t in active_tasks if t.stage in ("ai", "ai_analysis", "cv_scoring", "cv_parsing", "vacancy_extract") and t.status == "pending")
        pr_scrape = sum(1 for t in active_tasks if t.stage == "scraping" and t.status == "processing")
        pr_ai = sum(1 for t in active_tasks if t.stage in ("ai", "ai_analysis", "cv_scoring", "cv_parsing", "vacancy_extract") and t.status == "processing")

        total_pending = p_scrape + p_ai
        total_processing = pr_scrape + pr_ai
        total_remaining = len(active_tasks)

        stats = await self.redis.hgetall(f"{STATS_KEY}:{user_id}" if user_id is not None else STATS_KEY)
        completed = int(stats.get("completed", 0))
        failed = int(stats.get("failed", 0))

        recent_ids = await self.redis.lrange(f"{RECENT_LIST}:{user_id}" if user_id is not None else RECENT_LIST, 0, 19)
        recent_tasks = []
        if recent_ids:
            pipe = self.redis.pipeline()
            for tid in recent_ids:
                pipe.get(f"{TASK_KEY_PREFIX}{tid}")
            raw_tasks = await pipe.execute()

            for raw in raw_tasks:
                if raw:
                    try:
                        task = JobTask.from_dict(json.loads(raw))
                        if user_id is None or task.user_id == user_id:
                            recent_tasks.append(task.to_info())
                    except Exception as e:
                        logger.warning(f"Error decoding task JSON: {e}")

        return QueueStatusResponse(
            pending=total_pending,
            processing=total_processing,
            total_remaining=total_remaining,
            completed=completed,
            failed=failed,
            pending_scrape=p_scrape,
            pending_ai=p_ai,
            processing_scrape=pr_scrape,
            processing_ai=pr_ai,
            recent_tasks=recent_tasks,
        )

    async def get_active_links(self, user_id: int) -> QueueLinksResponse:
        with SessionLocal() as db:
            items = (
                db.query(ProcessingQueueItem)
                .filter(
                    ProcessingQueueItem.user_id == user_id,
                    ProcessingQueueItem.status.in_(["pending", "processing", "failed"]),
                )
                .order_by(ProcessingQueueItem.created_at.desc())
                .all()
            )
            total = len(items)
            pending_count = sum(1 for item in items if item.status == "pending")
            processing_count = sum(1 for item in items if item.status == "processing")
            failed_count = sum(1 for item in items if item.status == "failed")
            links = [ProcessingLinkInfo.model_validate(item) for item in items]
            return QueueLinksResponse(
                links=links,
                total=total,
                pending_count=pending_count,
                processing_count=processing_count,
                failed_count=failed_count,
            )

    async def publish_queue_state(self, user_id: int) -> None:
        """Publish the full queue snapshot (links, stages, counters) to the user's Mercure topic."""
        state = await self.get_active_links(user_id=user_id)
        await publish_mercure_event(
            event_type=EVENT_QUEUE_STATE,
            data=state.model_dump(mode="json"),
            topic=f"vacancies:{user_id}",
        )

    async def get_link_info(self, task_id: str, user_id: int) -> Optional[ProcessingLinkInfo]:
        with SessionLocal() as db:
            item = (
                db.query(ProcessingQueueItem)
                .filter(
                    ProcessingQueueItem.task_id == task_id,
                    ProcessingQueueItem.user_id == user_id,
                )
                .first()
            )
            if not item:
                return None
            return ProcessingLinkInfo.model_validate(item)

    async def get_active_tasks(self, user_id: Optional[int] = None) -> List[TaskInfo]:
        if not self.redis:
            return []
            
        if user_id is not None:
            active_ids = list(await self.redis.smembers(f"linkedin:active:user:{user_id}"))
        else:
            active_ids = []
            active_ids.extend(await self.redis.lrange(SCRAPE_QUEUE_KEY, 0, -1))
            active_ids.extend(await self.redis.lrange(AI_QUEUE_KEY, 0, -1))
            active_ids.extend(await self.redis.smembers(SCRAPE_PROCESSING_SET))
            active_ids.extend(await self.redis.smembers(AI_PROCESSING_SET))
            active_ids.extend(await self.redis.zrange(RETRY_ZSET, 0, -1))
            active_ids.extend(await self.redis.zrange(AI_RETRY_ZSET, 0, -1))
            active_ids.extend(await self.redis.lrange("queue:extension", 0, -1))
        
        # Deduplicate
        active_ids = list(set([aid.decode('utf-8') if isinstance(aid, bytes) else aid for aid in active_ids]))
        
        tasks = []
        if active_ids:
            pipe = self.redis.pipeline()
            for tid in active_ids:
                pipe.get(f"{TASK_KEY_PREFIX}{tid}")
            raw_tasks = await pipe.execute()
            
            for task_id, raw in zip(active_ids, raw_tasks):
                if not raw and user_id is not None:
                    await self.redis.srem(f"linkedin:active:user:{user_id}", task_id)
                if raw:
                    try:
                        task = JobTask.from_dict(json.loads(raw))
                        if user_id is not None and task.status in ("completed", "failed", "cancelled"):
                            await self.redis.srem(f"linkedin:active:user:{user_id}", task_id)
                        if task.status not in ("completed", "failed", "cancelled") and (user_id is None or task.user_id == user_id):
                            tasks.append(task.to_info())
                    except Exception as e:
                        logger.warning(f"Error decoding task JSON: {e}")
                        
        return tasks

    async def remove_task(self, task_id: str, user_id: Optional[int] = None) -> bool:
        sync_db_queue_item(task_id, "cancelled", "cancelled", None, None, None)
        if not self.redis:
            return False
            
        raw = await self.redis.get(f"{TASK_KEY_PREFIX}{task_id}")
        if not raw:
            return True
            
        try:
            task_dict = json.loads(raw)
            task = JobTask.from_dict(task_dict)
            if user_id is not None and task.user_id != user_id:
                return False
                
            # Remove from queues (0 means remove all occurrences)
            await self.redis.lrem(SCRAPE_QUEUE_KEY, 0, task_id)
            await self.redis.lrem(AI_QUEUE_KEY, 0, task_id)
            await self.redis.lrem("queue:extension", 0, task_id)
            await self.redis.zrem(RETRY_ZSET, task_id)
            await self.redis.zrem(AI_RETRY_ZSET, task_id)
            await self.redis.delete(f"{SCRAPE_PAYLOAD_KEY_PREFIX}{task_id}")
            
            # Remove from processing sets
            await self.redis.srem(SCRAPE_PROCESSING_SET, task_id)
            await self.redis.srem(AI_PROCESSING_SET, task_id)
            if user_id is not None:
                await self.redis.srem(f"linkedin:active:user:{user_id}", task_id)
            
            # We'll just update its status in DB and Redis.
            task.status = "cancelled"
            await self.redis.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
            
            total_remaining = await self._calculate_total_remaining(user_id=user_id)
            mercure_topic = f"vacancies:{user_id}" if user_id else "vacancies"
            
            from .mercure import publish_mercure_event, EVENT_QUEUE_UPDATED, MSG_QUEUE_UPDATED
            await publish_mercure_event(
                    event_type=EVENT_QUEUE_UPDATED,
                    data={
                        "message_code": MSG_QUEUE_UPDATED,
                        "total_remaining": total_remaining,
                        "task_id": task_id,
                        "status": "cancelled",
                    },
                    topic=mercure_topic,
                )
            return True
        except Exception as e:
            logger.error(f"Error removing task {task_id}: {e}")
            return False

    async def clear_user_queue(self, user_id: int) -> int:
        """Cancel and remove all active and failed queue links for a specific user."""
        all_task_ids = set()

        # 1. Collect and update all active/failed items in DB
        try:
            with SessionLocal() as db:
                items = db.query(ProcessingQueueItem).filter(
                    ProcessingQueueItem.user_id == user_id,
                    ProcessingQueueItem.status.in_(["pending", "processing", "failed"]),
                ).all()
                for item in items:
                    all_task_ids.add(item.task_id)
                    item.status = "cancelled"
                    item.stage = "cancelled"
                    item.updated_at = datetime.datetime.utcnow()
                db.commit()
        except Exception as e:
            logger.error(f"Error updating ProcessingQueueItems on clear_user_queue: {e}")

        # 2. Collect from Redis active user set if connected
        if self.redis:
            try:
                redis_task_ids = await self.redis.smembers(f"linkedin:active:user:{user_id}")
                for tid in redis_task_ids:
                    t_str = tid.decode("utf-8") if isinstance(tid, bytes) else tid
                    all_task_ids.add(t_str)

                if all_task_ids:
                    task_id_list = list(all_task_ids)
                    async with self.redis.pipeline(transaction=True) as pipe:
                        for tid in task_id_list:
                            pipe.lrem(SCRAPE_QUEUE_KEY, 0, tid)
                            pipe.lrem(AI_QUEUE_KEY, 0, tid)
                            pipe.lrem("queue:extension", 0, tid)
                            pipe.zrem(RETRY_ZSET, tid)
                            pipe.zrem(AI_RETRY_ZSET, tid)
                            pipe.delete(f"{SCRAPE_PAYLOAD_KEY_PREFIX}{tid}")
                            pipe.srem(SCRAPE_PROCESSING_SET, tid)
                            pipe.srem(AI_PROCESSING_SET, tid)
                            pipe.get(f"{TASK_KEY_PREFIX}{tid}")

                        results = await pipe.execute()

                        raw_tasks = results[-len(task_id_list):]
                        async with self.redis.pipeline(transaction=True) as pipe2:
                            for tid, raw in zip(task_id_list, raw_tasks):
                                if raw:
                                    try:
                                        t_dict = json.loads(raw)
                                        t_dict["status"] = "cancelled"
                                        pipe2.set(f"{TASK_KEY_PREFIX}{tid}", json.dumps(t_dict), ex=TASK_TTL)
                                    except Exception:
                                        pass
                            pipe2.delete(f"linkedin:active:user:{user_id}")
                            await pipe2.execute()
                else:
                    await self.redis.delete(f"linkedin:active:user:{user_id}")

            except Exception as e:
                logger.error(f"Error clearing Redis tasks in clear_user_queue: {e}")

        # 3. Publish Mercure event
        total_remaining = await self._calculate_total_remaining(user_id=user_id)
        mercure_topic = f"vacancies:{user_id}"
        from .mercure import publish_mercure_event, EVENT_QUEUE_UPDATED, MSG_QUEUE_UPDATED
        await publish_mercure_event(
            event_type=EVENT_QUEUE_UPDATED,
            data={
                "message_code": MSG_QUEUE_UPDATED,
                "total_remaining": total_remaining,
                "cleared_count": len(all_task_ids),
            },
            topic=mercure_topic,
        )
        await self.publish_queue_state(user_id)
        return len(all_task_ids)



    # -------------------------------------------------------------------------
    # Stage 1: Scraping Worker Loop
    # -------------------------------------------------------------------------
    async def _scrape_worker_loop(self, worker_id: int):
        logger.info(f"Scrape worker {worker_id} started loop")
        while self._running:
            try:
                item = await self.redis.blpop(SCRAPE_QUEUE_KEY, timeout=1)
                if not item:
                    continue

                _, task_id = item
            except asyncio.CancelledError:
                break
            except Exception as e:
                if self._running:
                    logger.error(f"Scrape worker {worker_id} error popping queue: {e}")
                    await asyncio.sleep(1)
                continue

            await self.redis.sadd(SCRAPE_PROCESSING_SET, task_id)
            task_user_id = None
            try:
                raw = await self.redis.get(f"{TASK_KEY_PREFIX}{task_id}")
                if raw:
                    try:
                        t = JobTask.from_dict(json.loads(raw))
                        task_user_id = t.user_id
                    except Exception:
                        pass
                await self._process_scrape_task(task_id)
            except Exception as e:
                logger.error(f"Scrape worker {worker_id} uncaught error on task {task_id}: {e}", exc_info=True)
            finally:
                await self.redis.srem(SCRAPE_PROCESSING_SET, task_id)

                if task_user_id:
                    user_rem = await self._calculate_total_remaining(user_id=task_user_id)
                    if user_rem == 0:
                        await publish_mercure_event(
                            event_type=EVENT_QUEUE_UPDATED,
                            data={
                                "message_code": MSG_QUEUE_UPDATED,
                                "total_remaining": 0,
                            },
                            topic=f"vacancies:{task_user_id}",
                        )
                        await self.publish_queue_state(task_user_id)

                total_rem = await self._calculate_total_remaining(user_id=None)
                if total_rem == 0:
                    await publish_mercure_event(
                        event_type=EVENT_QUEUE_UPDATED,
                        data={
                            "message_code": MSG_QUEUE_UPDATED,
                            "total_remaining": 0,
                        },
                        topic="vacancies",
                    )

    async def _process_scrape_task(self, task_id: str):
        raw = await self.redis.get(f"{TASK_KEY_PREFIX}{task_id}")
        if not raw:
            logger.error(f"Task payload {task_id} not found in Redis for scraping")
            return

        task = JobTask.from_dict(json.loads(raw))
        if task.status == "cancelled":
            logger.info(f"[Stage 1 - Scrape] Task {task_id} is cancelled, aborting.")
            return
        if not task.user_id:
            raise ValueError("Queue task requires an owner")
        task.status = "processing"
        task.stage = "scraping"
        task.updated_at = time.time()
        await self.redis.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
        sync_db_queue_item(task_id, "processing", "scraping", task.attempts, None, task.vacancy_id)

        mercure_topic = f"vacancies:{task.user_id}" if task.user_id else "vacancies"
        await publish_mercure_event(
            event_type=EVENT_QUEUE_UPDATED,
            data={
                "message_code": MSG_QUEUE_UPDATED,
                "task_id": task_id,
                "stage": "scraping",
                "status": "processing",
            },
            topic=mercure_topic,
        )

        logger.info(f"[Stage 1 - Scrape] Processing task {task.task_id} for URL: {task.url}")

        try:
            # Check if payload (html or pre-scraped fields) was cached for this task
            cached_payload_raw = await self.redis.get(f"{SCRAPE_PAYLOAD_KEY_PREFIX}{task_id}")
            cached_payload = json.loads(cached_payload_raw) if cached_payload_raw else {}

            # 1. Scrape job publicly via parser registry or use cached payload
            needs_extension = False
            scraped = {}
            if cached_payload.get("scraped"):
                scraped = cached_payload["scraped"]
            elif cached_payload.get("html"):
                scraped = await scrape_job(task.url, html=cached_payload["html"])
            elif task.url.startswith("https://example.com/mock/jobs/"):
                import random
                await asyncio.sleep(random.uniform(0.5, 1.5))
            else:
                parser = parser_registry.find(task.url)
                if parser and parser.needs_extension:
                    needs_extension = True
                else:
                    scraped = await scrape_job(task.url)

                if not needs_extension and scraped.get("title") == "Не удалось загрузить страницу":
                    needs_extension = True

            if cached_payload_raw:
                await self.redis.delete(f"{SCRAPE_PAYLOAD_KEY_PREFIX}{task_id}")

            if needs_extension:
                task.status = "pending_extension"
                task.updated_at = time.time()
                await self.redis.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                await self.redis.rpush("queue:extension", task_id)
                await self.redis.srem(SCRAPE_PROCESSING_SET, task_id)
                sync_db_queue_item(task_id, "pending", "scraping", task.attempts, None, task.vacancy_id)
                
                total_rem = await self._calculate_total_remaining(user_id=task.user_id)
                mercure_topic = f"vacancies:{task.user_id}" if task.user_id else "vacancies"
                
                from .mercure import EVENT_EXTENSION_TASK, MSG_EXTENSION_TASK
                
                await publish_mercure_event(
                    event_type=EVENT_QUEUE_UPDATED,
                    data={
                        "message_code": MSG_QUEUE_UPDATED,
                        "total_remaining": total_rem,
                    },
                    topic=mercure_topic,
                )
                
                await publish_mercure_event(
                    event_type=EVENT_EXTENSION_TASK,
                    data={
                        "message_code": MSG_EXTENSION_TASK,
                        "task_id": task_id,
                        "url": task.url
                    },
                    topic=mercure_topic,
                )
                logger.info(f"[Stage 1 - Scrape] Task {task.task_id} marked as pending_extension")
                return

            # 2. Save/update initial vacancy in Database immediately
            with SessionLocal() as db:
                job_id = scraped.get("job_id") or extract_job_id(task.url)
                existing = None
                if task.vacancy_id:
                    existing = db.query(Vacancy).filter(Vacancy.id == task.vacancy_id, Vacancy.user_id == task.user_id).first()
                if not existing and job_id:
                    existing = db.query(Vacancy).filter(Vacancy.job_id == job_id, Vacancy.user_id == task.user_id).first()
                if not existing:
                    existing = db.query(Vacancy).filter(Vacancy.url == task.url, Vacancy.user_id == task.user_id).first()

                initial_tags = list(task.default_tags)
                if existing:
                    existing.url = task.url
                    if scraped.get("job_id"):
                        existing.job_id = scraped["job_id"]
                    if scraped.get("title") and not is_closed_bogus_title(scraped["title"]):
                        existing.title = scraped["title"][:1000]
                    if scraped.get("company") and scraped["company"] not in ("Unknown", "Unknown Company"):
                        existing.company = scraped["company"]
                    if scraped.get("company_url"):
                        existing.company_url = scraped["company_url"]
                    if scraped.get("location"):
                        existing.location = scraped["location"]
                    if scraped.get("city"):
                        existing.city = scraped["city"]
                    if scraped.get("country"):
                        existing.country = scraped["country"]
                    if scraped.get("description"):
                        existing.description = scraped["description"]
                    if scraped.get("company_info"):
                        existing.company_info = scraped["company_info"]

                    current_tags = set(existing.tags or [])
                    for t in initial_tags:
                        current_tags.add(t)
                    existing.tags = list(current_tags)

                    if scraped.get("salary_min") is not None:
                        existing.salary_min = scraped["salary_min"]
                    if scraped.get("salary_max") is not None:
                        existing.salary_max = scraped["salary_max"]
                    if scraped.get("salary_currency") is not None:
                        existing.salary_currency = scraped["salary_currency"]
                    if scraped.get("salary_period") is not None:
                        existing.salary_period = scraped["salary_period"]
                    if scraped.get("workplace_type"):
                        existing.workplace_type = scraped["workplace_type"]
                    if scraped.get("is_closed") is not None:
                        existing.is_closed = scraped["is_closed"]
                    elif is_closed_bogus_title(scraped.get("title")):
                        existing.is_closed = True
                    if scraped.get("source"):
                        existing.source = scraped["source"]

                    if not existing.user_id and task.user_id:
                        existing.user_id = task.user_id
                    db.commit()
                    db.refresh(existing)
                    saved_vacancy = existing
                    event_type = "vacancy_updated"
                else:
                    init_status = STATUS_NOT_CONTACTED
                    try:
                        from .main import get_user_initial_status
                        init_status = get_user_initial_status(db, task.user_id)
                    except Exception:
                        pass

                    new_title = scraped.get("title")
                    is_new_closed = bool(scraped.get("is_closed") or (new_title and is_closed_bogus_title(new_title)))
                    if not new_title or is_closed_bogus_title(new_title):
                        new_title = f"{scraped.get('company') or 'Job'} (Closed)" if is_new_closed else "Untitled Vacancy"

                    new_v = Vacancy(
                        user_id=task.user_id,
                        job_id=scraped.get("job_id"),
                        source=scraped.get("source"),
                        url=task.url,
                        title=new_title[:1000],
                        company=scraped.get("company") or "Unknown Company",
                        company_url=scraped.get("company_url"),
                        company_info=scraped.get("company_info"),
                        location=scraped.get("location"),
                        city=scraped.get("city"),
                        country=scraped.get("country"),
                        description=scraped.get("description"),
                        workplace_type=scraped.get("workplace_type"),
                        is_closed=is_new_closed,
                        salary_min=scraped.get("salary_min"),
                        salary_max=scraped.get("salary_max"),
                        salary_currency=scraped.get("salary_currency"),
                        salary_period=scraped.get("salary_period"),
                        ai_summary=None,
                        tech_stack=[],
                        tags=initial_tags,
                        status=init_status,
                    )
                    db.add(new_v)
                    db.flush()
                    db.add(VacancyStatusHistory(
                        vacancy_id=new_v.id,
                        from_status=None,
                        to_status=new_v.status,
                        created_at=new_v.created_at,
                    ))
                    db.commit()
                    db.refresh(new_v)
                    saved_vacancy = new_v
                    event_type = "vacancy_created"

                task.vacancy_id = saved_vacancy.id
                task.title = saved_vacancy.title
                task.company = saved_vacancy.company
                vacancy_data = VacancyResponse.model_validate(saved_vacancy).model_dump(mode="json")

            # 3. Publish Mercure SSE: vacancy card appears on Kanban immediately!
            total_rem = await self._calculate_total_remaining(user_id=task.user_id)
            logger.info(
                f"[Stage 1 - Scrape] Saved vacancy {saved_vacancy.id}: '{saved_vacancy.title}' "
                f"({saved_vacancy.company}) for user {task.user_id}. Pushing to Stage 2 (AI queue)..."
            )

            mercure_topic = f"vacancies:{task.user_id}" if task.user_id else "vacancies"
            await publish_mercure_event(
                event_type=event_type,
                data={
                    "message_code": MSG_VACANCY_CREATED if event_type == EVENT_VACANCY_CREATED else MSG_VACANCY_UPDATED,
                    "vacancy": vacancy_data,
                    "task_id": task.task_id,
                    "batch_id": task.batch_id,
                    "url": task.url,
                    "total_remaining": total_rem,
                },
                topic=mercure_topic,
            )

            # Check if task was cancelled while scraping was running
            raw_check = await self.redis.get(f"{TASK_KEY_PREFIX}{task_id}")
            if raw_check:
                current_state = JobTask.from_dict(json.loads(raw_check))
                if current_state.status == "cancelled":
                    logger.info(f"[Stage 1 - Scrape] Task {task_id} was cancelled during scrape; aborting before AI.")
                    return

            # 4. Enqueue into Stage 2 (AI Queue)
            has_desc = bool(saved_vacancy.description and saved_vacancy.description.strip())
            is_upwork = "upwork.com" in task.url.lower()
            upwork_needs_cv_scoring = False
            if is_upwork and has_desc and (task.force_cv_scoring or saved_vacancy.status == STATUS_NOT_CONTACTED):
                with SessionLocal() as db:
                    approved_cv = db.query(ApprovedCV).filter(ApprovedCV.user_id == task.user_id).first()
                    upwork_needs_cv_scoring = bool(approved_cv and approved_cv.content and approved_cv.content.strip())

            if (is_upwork and not upwork_needs_cv_scoring) or not has_desc:
                task.status = "completed"
                task.stage = "completed"
                task.updated_at = time.time()
                async with self.redis.pipeline(transaction=True) as pipe:
                    pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                    pipe.hincrby(STATS_KEY, "completed", 1)
                    pipe.hincrby(f"{STATS_KEY}:{task.user_id}", "completed", 1)
                    pipe.srem(SCRAPE_PROCESSING_SET, task_id)
                    pipe.srem(f"linkedin:active:user:{task.user_id}", task_id)
                    await pipe.execute()
                sync_db_queue_item(task_id, "completed", "completed", task.attempts, None, saved_vacancy.id)
                
                total_rem = await self._calculate_total_remaining(user_id=task.user_id)
                if total_rem == 0:
                    topics = ["vacancies"]
                    if task.user_id:
                        topics.append(f"vacancies:{task.user_id}")
                    for top in topics:
                        await publish_mercure_event(
                            event_type=EVENT_QUEUE_UPDATED,
                            data={"message_code": MSG_QUEUE_UPDATED, "total_remaining": 0},
                            topic=top,
                        )
                    if task.user_id:
                        await self.publish_queue_state(task.user_id)
            else:
                next_stage = "cv_scoring" if is_upwork else "ai_analysis"
                task.stage = next_stage
                task.status = "pending"
                task.updated_at = time.time()

                async with self.redis.pipeline(transaction=True) as pipe:
                    pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                    pipe.rpush(AI_QUEUE_KEY, task_id)
                    pipe.srem(SCRAPE_PROCESSING_SET, task_id)
                    await pipe.execute()
                sync_db_queue_item(task_id, "pending", next_stage, task.attempts, None, saved_vacancy.id)

        except Exception as e:
            await self._fail_or_retry(task, e)

    # -------------------------------------------------------------------------
    # Retry policy (exponential backoff)
    # -------------------------------------------------------------------------
    @staticmethod
    def _retry_delay(attempts: int) -> int:
        return RETRY_BASE_DELAY * (2 ** max(attempts - 1, 0))

    async def _fail_or_retry(self, task: JobTask, error, error_code: str = ERR_SCRAPE_FAILED) -> bool:
        """Handle a failure of the scraping stage.

        Schedules a retry with growing delay until MAX_TASK_ATTEMPTS is reached,
        then marks the task as permanently failed. Returns True if the task failed for good.
        """
        task_id = task.task_id
        now = time.time()
        task.attempts += 1
        task.stage = "scraping"
        task.error = str(error)
        task.updated_at = now

        if task.attempts < MAX_TASK_ATTEMPTS:
            delay = self._retry_delay(task.attempts)
            task.status = "pending"
            task.next_retry_at = now + delay
            async with self.redis.pipeline(transaction=True) as pipe:
                pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                pipe.zadd(RETRY_ZSET, {task_id: task.next_retry_at})
                pipe.lrem("queue:extension", 0, task_id)
                pipe.srem(SCRAPE_PROCESSING_SET, task_id)
                await pipe.execute()
            sync_db_queue_item(task_id, "pending", "scraping", task.attempts, str(error), task.vacancy_id)
            logger.warning(
                f"[Stage 1 - Scrape] Task {task_id} failed for {task.url} "
                f"(attempt {task.attempts}/{MAX_TASK_ATTEMPTS}): {error}. Retrying in {delay}s"
            )
            return False

        task.status = "failed"
        task.stage = "failed"
        task.next_retry_at = None
        async with self.redis.pipeline(transaction=True) as pipe:
            pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
            pipe.hincrby(STATS_KEY, "failed", 1)
            pipe.hincrby(f"{STATS_KEY}:{task.user_id}", "failed", 1)
            pipe.zrem(RETRY_ZSET, task_id)
            pipe.lrem("queue:extension", 0, task_id)
            pipe.srem(SCRAPE_PROCESSING_SET, task_id)
            await pipe.execute()

        sync_db_queue_item(task_id, "failed", "failed", task.attempts, str(error), task.vacancy_id)

        total_rem = await self._calculate_total_remaining(user_id=task.user_id)
        logger.error(
            f"[Stage 1 - Scrape] Task {task_id} failed permanently for {task.url} "
            f"after {task.attempts} attempts: {error}"
        )

        try:
            import sentry_sdk
            with sentry_sdk.isolation_scope() as scope:
                scope.set_tag("task_stage", "scraping")
                scope.set_tag("permanent_failure", True)
                scope.set_extra("task_id", task_id)
                scope.set_extra("url", task.url)
                scope.set_extra("attempts", task.attempts)
                scope.set_extra("max_attempts", MAX_TASK_ATTEMPTS)
                scope.set_extra("user_id", task.user_id)
                scope.set_extra("batch_id", task.batch_id)
                if isinstance(error, Exception):
                    sentry_sdk.capture_exception(error)
                else:
                    sentry_sdk.capture_message(
                        f"Task {task_id} failed permanently after {task.attempts} attempts: {error}",
                        level="error"
                    )
        except Exception as sentry_err:
            logger.debug(f"Failed to report permanent scrape failure to Sentry: {sentry_err}")

        mercure_topic = f"vacancies:{task.user_id}" if task.user_id else "vacancies"
        await publish_mercure_event(
            event_type=EVENT_TASK_FAILED,
            data={
                "message_code": MSG_TASK_FAILED,
                "error_code": error_code,
                "task_id": task_id,
                "batch_id": task.batch_id,
                "url": task.url,
                "total_remaining": total_rem,
            },
            topic=mercure_topic,
        )
        return True

    async def _retry_promoter_loop(self):
        """Moves tasks whose backoff delay has elapsed back to their respective queues."""
        while self._running:
            try:
                # Stage 1: scrape retries
                due_scrape = await self.redis.zrangebyscore(RETRY_ZSET, "-inf", time.time())
                for task_id in due_scrape:
                    if await self.redis.zrem(RETRY_ZSET, task_id):
                        await self.redis.rpush(SCRAPE_QUEUE_KEY, task_id)
                        logger.info(f"[Retry] Task {task_id} re-queued for scraping")

                # Stage 2: AI / CV scoring retries
                due_ai = await self.redis.zrangebyscore(AI_RETRY_ZSET, "-inf", time.time())
                for task_id in due_ai:
                    if await self.redis.zrem(AI_RETRY_ZSET, task_id):
                        await self.redis.rpush(AI_QUEUE_KEY, task_id)
                        logger.info(f"[Retry] Task {task_id} re-queued for AI processing")

                await asyncio.sleep(1)
            except asyncio.CancelledError:
                break
            except Exception as e:
                if self._running:
                    logger.error(f"Retry promoter error: {e}")
                    await asyncio.sleep(2)

    async def report_extension_failure(self, task_id: str, error: str) -> dict:
        """Called when the browser extension could not open/parse the page."""
        raw = await self.redis.get(f"{TASK_KEY_PREFIX}{task_id}")
        if not raw:
            return {"status": "error", "message": "Task not found"}

        task = JobTask.from_dict(json.loads(raw))
        if not task.user_id:
            return {"status": "error", "message": "Queue task requires an owner"}
        if task.status != "pending_extension":
            return {"status": "already_processed"}

        failed_for_good = await self._fail_or_retry(task, error or "Extension failed to parse page")
        return {"status": "failed" if failed_for_good else "retry_scheduled", "attempts": task.attempts}


    # -------------------------------------------------------------------------
    # Stage 2: AI Summarization Worker Loop
    # -------------------------------------------------------------------------
    async def _ai_worker_loop(self, worker_id: int):
        logger.info(f"AI worker {worker_id} started loop")
        while self._running:
            try:
                item = await self.redis.blpop(AI_QUEUE_KEY, timeout=1)
                if not item:
                    continue

                _, task_id = item
            except asyncio.CancelledError:
                break
            except Exception as e:
                if self._running:
                    logger.error(f"AI worker {worker_id} error popping queue: {e}")
                    await asyncio.sleep(1)
                continue

            await self.redis.sadd(AI_PROCESSING_SET, task_id)
            task_user_id = None
            try:
                raw = await self.redis.get(f"{TASK_KEY_PREFIX}{task_id}")
                if raw:
                    try:
                        t = JobTask.from_dict(json.loads(raw))
                        task_user_id = t.user_id
                    except Exception:
                        pass
                await self._process_ai_task(task_id)
            except Exception as e:
                logger.error(f"AI worker {worker_id} uncaught error on task {task_id}: {e}", exc_info=True)
            finally:
                await self.redis.srem(AI_PROCESSING_SET, task_id)

                # Check if all queues and workers are idle for this user
                if task_user_id:
                    user_rem = await self._calculate_total_remaining(user_id=task_user_id)
                    if user_rem == 0:
                        await publish_mercure_event(
                            event_type=EVENT_QUEUE_UPDATED,
                            data={
                                "message_code": MSG_QUEUE_UPDATED,
                                "total_remaining": 0,
                            },
                            topic=f"vacancies:{task_user_id}",
                        )
                        await self.publish_queue_state(task_user_id)

                # Check if all queues and workers are idle globally
                total_rem = await self._calculate_total_remaining(user_id=None)
                if total_rem == 0:
                    await publish_mercure_event(
                        event_type=EVENT_QUEUE_UPDATED,
                        data={
                            "message_code": MSG_QUEUE_UPDATED,
                            "total_remaining": 0,
                        },
                        topic="vacancies",
                    )

    async def _process_ai_task(self, task_id: str):
        raw = await self.redis.get(f"{TASK_KEY_PREFIX}{task_id}")
        if not raw:
            logger.error(f"Task payload {task_id} not found in Redis for AI processing")
            return

        task = JobTask.from_dict(json.loads(raw))
        if task.status == "cancelled":
            logger.info(f"[Stage 2 - AI] Task {task_id} was cancelled, skipping AI analysis.")
            return
        if not task.user_id:
            raise ValueError("Queue task requires an owner")
        is_cv_parsing = task.stage == "cv_parsing"
        is_cv_scoring_only = task.stage == "cv_scoring"
        active_stage = "cv_parsing" if is_cv_parsing else ("cv_scoring" if is_cv_scoring_only else "ai_analysis")
        task.status = "processing"
        task.stage = active_stage
        task.updated_at = time.time()
        await self.redis.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
        sync_db_queue_item(task_id, "processing", active_stage, task.attempts, None, task.vacancy_id)

        mercure_topic = f"vacancies:{task.user_id}" if task.user_id else "vacancies"
        await publish_mercure_event(
            event_type=EVENT_QUEUE_UPDATED,
            data={
                "message_code": MSG_QUEUE_UPDATED,
                "task_id": task_id,
                "stage": active_stage,
                "status": "processing",
            },
            topic=mercure_topic,
        )

        logger.info(f"[Stage 2 - AI] Processing task {task.task_id} ({active_stage}) for user {task.user_id}")

        try:
            user_id = task.user_id
            provider = os.getenv("LLM_PROVIDER")
            with SessionLocal() as db:
                language = get_setting_or_env(db, "locale", os.getenv("LOCALE", "ru"), user_id=user_id).lower()

            # -------------------------------------------------------------
            # Branch A: CV Parsing Task
            # -------------------------------------------------------------
            if is_cv_parsing:
                with SessionLocal() as db:
                    approved_cv = db.query(ApprovedCV).filter(ApprovedCV.user_id == user_id).first()
                    cv_content = approved_cv.content if approved_cv else None

                if not cv_content or not cv_content.strip():
                    logger.warning(f"[Stage 2 - AI] No approved CV content to parse for user {user_id}")
                else:
                    parsed = await parse_cv_qualifications_with_llm(
                        cv_text=cv_content,
                        provider=provider,
                        language=language,
                        db=None,
                        user_id=user_id,
                    )
                    with SessionLocal() as db:
                        approved_cv = db.query(ApprovedCV).filter(ApprovedCV.user_id == user_id).first()
                        if approved_cv:
                            approved_cv.parsed_profile = parsed
                            db.commit()
                            logger.info(f"[Stage 2 - AI] Successfully parsed and cached CV profile for user {user_id}")
                        vacancies = (
                            db.query(Vacancy)
                            .filter(Vacancy.user_id == user_id, Vacancy.status == STATUS_NOT_CONTACTED)
                            .all()
                        )
                        for v in vacancies:
                            db.expunge(v)

                    if vacancies:
                        await self.enqueue_cv_scoring(vacancies, user_id=user_id, force=True)

                task.status = "completed"
                task.stage = "completed"
                task.updated_at = time.time()
                async with self.redis.pipeline(transaction=True) as pipe:
                    pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                    pipe.hincrby(STATS_KEY, "completed", 1)
                    pipe.hincrby(f"{STATS_KEY}:{task.user_id}", "completed", 1)
                    pipe.srem(AI_PROCESSING_SET, task_id)
                    pipe.srem(f"linkedin:active:user:{task.user_id}", task_id)
                    await pipe.execute()
                sync_db_queue_item(task_id, "completed", "completed", task.attempts, None, None)
                await self.publish_queue_state(user_id)
                return

            # -------------------------------------------------------------
            # Branch B: Vacancy Analysis & Scoring Tasks
            # -------------------------------------------------------------
            with SessionLocal() as db:
                vacancy = db.query(Vacancy).filter(Vacancy.id == task.vacancy_id, Vacancy.user_id == task.user_id).first()
                if not vacancy:
                    raise RuntimeError(f"Vacancy #{task.vacancy_id} not found in DB")
                vac_id = vacancy.id
                vac_url = vacancy.url or ""
                vac_source = vacancy.source or ""
                vac_title = vacancy.title
                vac_company = vacancy.company
                vac_location = vacancy.location or ""
                vac_description = vacancy.description or ""
                vac_extracted_reqs = vacancy.extracted_requirements
                parser = parser_registry.find(vac_url) if vac_url else None
                is_universal = bool((parser and parser.name == "universal") or vac_source == "Universal" or "." in vac_source)

            has_description = bool(vac_description and vac_description.strip())
            if not has_description:
                logger.info(f"[Stage 2 - AI] Vacancy #{vac_id} has no description; skipping AI content generation.")
                task.status = "completed"
                task.stage = "completed"
                task.updated_at = time.time()
                async with self.redis.pipeline(transaction=True) as pipe:
                    pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                    pipe.hincrby(STATS_KEY, "completed", 1)
                    pipe.hincrby(f"{STATS_KEY}:{task.user_id}", "completed", 1)
                    pipe.srem(AI_PROCESSING_SET, task_id)
                    pipe.srem(f"linkedin:active:user:{task.user_id}", task_id)
                    await pipe.execute()
                sync_db_queue_item(task_id, "completed", "completed", task.attempts, None, vac_id)
                return

            if not is_cv_scoring_only:
                # 1. Summarization & metadata extraction (outside DB session)
                llm_res = await analyze_vacancy_with_llm(
                    title=vac_title,
                    company="" if is_universal and vac_company == vac_source else vac_company,
                    location=vac_location,
                    description=vac_description,
                    provider=provider,
                    language=language,
                    db=None,
                    user_id=user_id,
                )

                effective_title = vac_title
                if llm_res.get("title") and (is_universal or not vac_title or vac_title.startswith("http") or vac_title in ("Не удалось загрузить страницу", "Untitled Vacancy")):
                    effective_title = llm_res["title"]

                # 2. Extract structured requirements (outside DB session)
                vac_full_desc = f"{effective_title}\n{vac_description}"
                extracted_reqs = await extract_vacancy_requirements_with_llm(
                    vacancy_text=vac_full_desc,
                    provider=provider,
                    language=language,
                    db=None,
                    user_id=user_id,
                )

                # Save results and read CV state in a short DB session
                needs_cv_parsing = False
                vacancy_for_scoring = None
                with SessionLocal() as db:
                    vacancy = db.query(Vacancy).filter(Vacancy.id == vac_id, Vacancy.user_id == user_id).first()
                    if not vacancy:
                        raise RuntimeError(f"Vacancy #{vac_id} not found in DB")

                    if llm_res.get("title") and (is_universal or not vacancy.title or vacancy.title.startswith("http") or vacancy.title in ("Не удалось загрузить страницу", "Untitled Vacancy")):
                        vacancy.title = llm_res["title"]
                    if llm_res.get("company") and (is_universal or not vacancy.company or vacancy.company in ("Unknown Company", "Загрузка...", vacancy.source)):
                        vacancy.company = llm_res["company"]
                    if llm_res.get("location") and (not vacancy.location or vacancy.location == "Not specified"):
                        vacancy.location = llm_res["location"]
                    if llm_res.get("city") and (not vacancy.city or str(vacancy.city).strip().isdigit()):
                        vacancy.city = llm_res["city"]
                    if llm_res.get("country") and (not vacancy.country or str(vacancy.country).strip().isdigit()):
                        vacancy.country = llm_res["country"]
                    if llm_res.get("summary"):
                        vacancy.ai_summary = llm_res["summary"]
                    if llm_res.get("tech_stack"):
                        vacancy.tech_stack = llm_res["tech_stack"]
                    if llm_res.get("company_info") and not vacancy.company_info:
                        vacancy.company_info = llm_res["company_info"]
                    if llm_res.get("salary_min") is not None:
                        vacancy.salary_min = llm_res["salary_min"]
                    if llm_res.get("salary_max") is not None:
                        vacancy.salary_max = llm_res["salary_max"]
                    if llm_res.get("salary_currency") is not None:
                        vacancy.salary_currency = llm_res["salary_currency"]
                    if llm_res.get("salary_period") is not None:
                        vacancy.salary_period = llm_res["salary_period"]
                    if llm_res.get("workplace_type") and not vacancy.workplace_type:
                        vacancy.workplace_type = llm_res["workplace_type"]
                    if llm_res.get("is_closed") is not None:
                        vacancy.is_closed = llm_res["is_closed"]

                    vacancy.extracted_requirements = extracted_reqs
                    db.commit()
                    db.refresh(vacancy)
                    vacancy_resp = VacancyResponse.model_validate(vacancy)
                    vacancy_data = vacancy_resp.model_dump(mode="json")

                    approved_cv = db.query(ApprovedCV).filter(ApprovedCV.user_id == user_id).first()
                    if approved_cv and approved_cv.content and approved_cv.content.strip():
                        if not approved_cv.parsed_profile:
                            needs_cv_parsing = True
                        else:
                            db.expunge(vacancy)
                            vacancy_for_scoring = vacancy

                if needs_cv_parsing:
                    await self.enqueue_cv_parsing(user_id=user_id)
                elif vacancy_for_scoring is not None:
                    await self.enqueue_cv_scoring([vacancy_for_scoring], user_id=user_id, force=True)

                task.status = "completed"
                task.stage = "completed"
                task.updated_at = time.time()
                async with self.redis.pipeline(transaction=True) as pipe:
                    pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                    pipe.hincrby(STATS_KEY, "completed", 1)
                    pipe.hincrby(f"{STATS_KEY}:{task.user_id}", "completed", 1)
                    pipe.srem(AI_PROCESSING_SET, task_id)
                    pipe.srem(f"linkedin:active:user:{task.user_id}", task_id)
                    await pipe.execute()
                sync_db_queue_item(task_id, "completed", "completed", task.attempts, None, vac_id)

                total_rem = await self._calculate_total_remaining(user_id=task.user_id)
                await publish_mercure_event(
                    event_type=EVENT_VACANCY_UPDATED,
                    data={
                        "message_code": MSG_VACANCY_UPDATED,
                        "vacancy": vacancy_data,
                        "task_id": task.task_id,
                        "batch_id": task.batch_id,
                        "url": task.url,
                        "total_remaining": total_rem,
                    },
                    topic=mercure_topic,
                )
                return

            # -------------------------------------------------------------
            # Branch C: Dedicated CV Scoring Task (Two Prepared JSON Profiles)
            # -------------------------------------------------------------
            with SessionLocal() as db:
                approved_cv = db.query(ApprovedCV).filter(ApprovedCV.user_id == user_id).first()
                cv_has_content = bool(approved_cv and approved_cv.content and approved_cv.content.strip())
                cv_parsed_profile = approved_cv.parsed_profile if approved_cv else None
                cv_revision = approved_cv.revision if approved_cv else 1

            if not cv_has_content:
                logger.info(f"[Stage 2 - AI] No CV available for scoring vacancy #{vac_id}")
                task.status = "completed"
                task.stage = "completed"
                task.updated_at = time.time()
                async with self.redis.pipeline(transaction=True) as pipe:
                    pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                    pipe.hincrby(STATS_KEY, "completed", 1)
                    pipe.hincrby(f"{STATS_KEY}:{task.user_id}", "completed", 1)
                    pipe.srem(AI_PROCESSING_SET, task_id)
                    pipe.srem(f"linkedin:active:user:{task.user_id}", task_id)
                    await pipe.execute()
                sync_db_queue_item(task_id, "completed", "completed", task.attempts, None, vac_id)
                return

            # If CV is missing cached structured JSON, trigger preparation task and stop
            if not cv_parsed_profile:
                logger.info(f"[Stage 2 - AI] CV parsed_profile missing for user {user_id}. Enqueuing cv_parsing.")
                await self.enqueue_cv_parsing(user_id=user_id)
                task.status = "completed"
                task.stage = "completed"
                task.updated_at = time.time()
                async with self.redis.pipeline(transaction=True) as pipe:
                    pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                    pipe.srem(AI_PROCESSING_SET, task_id)
                    pipe.srem(f"linkedin:active:user:{task.user_id}", task_id)
                    await pipe.execute()
                sync_db_queue_item(task_id, "completed", "completed", task.attempts, None, vac_id)
                return

            if not vac_extracted_reqs:
                logger.info(f"[Stage 2 - AI] Vacancy extracted_requirements missing for #{vac_id}. Extracting now.")
                vac_full_desc = f"{vac_title}\n{vac_description}"
                vac_extracted_reqs = await extract_vacancy_requirements_with_llm(
                    vacancy_text=vac_full_desc,
                    provider=provider,
                    language=language,
                    db=None,
                    user_id=user_id,
                )
                with SessionLocal() as db:
                    vacancy = db.query(Vacancy).filter(Vacancy.id == vac_id, Vacancy.user_id == user_id).first()
                    if vacancy:
                        vacancy.extracted_requirements = vac_extracted_reqs
                        db.commit()

            # Execute matching on prepared JSON profiles (outside DB session)
            logger.info(f"[Stage 2 - AI] Running structured CV matching for vacancy #{vac_id} (user {user_id})")
            compat_res = await match_structured_profiles_with_llm(
                vacancy_profile=vac_extracted_reqs,
                cv_profile=cv_parsed_profile,
                provider=provider,
                language=language,
                db=None,
                user_id=user_id,
            )

            overall_score = float(compat_res.get("overallScore", 0.0))
            policy_version = str(compat_res.get("scoringPolicyVersion", "v2.0"))
            model_id = str(compat_res.get("model", provider or "llm"))
            now = datetime.datetime.utcnow()

            with SessionLocal() as db:
                vacancy = db.query(Vacancy).filter(Vacancy.id == vac_id, Vacancy.user_id == user_id).first()
                if not vacancy:
                    raise RuntimeError(f"Vacancy #{vac_id} not found in DB")

                vacancy.match_score = overall_score

                existing_analysis = db.query(VacancyCVAnalysis).filter(
                    VacancyCVAnalysis.vacancy_id == vac_id,
                    VacancyCVAnalysis.user_id == user_id,
                ).first()

                if existing_analysis:
                    existing_analysis.cv_revision = cv_revision
                    existing_analysis.scoring_policy_version = policy_version
                    existing_analysis.model_id = model_id
                    existing_analysis.overall_score = overall_score
                    existing_analysis.result = compat_res
                    existing_analysis.is_outdated = False
                    existing_analysis.updated_at = now
                else:
                    new_analysis = VacancyCVAnalysis(
                        user_id=user_id,
                        vacancy_id=vac_id,
                        cv_revision=cv_revision,
                        scoring_policy_version=policy_version,
                        model_id=model_id,
                        overall_score=overall_score,
                        result=compat_res,
                        is_outdated=False,
                        created_at=now,
                        updated_at=now,
                    )
                    db.add(new_analysis)

                db.commit()
                db.refresh(vacancy)
                vac_final_title = vacancy.title
                vacancy_resp = VacancyResponse.model_validate(vacancy)
                if compat_res:
                    try:
                        from .main import _build_vacancy_compatibility_response
                        vacancy_resp.compatibility = _build_vacancy_compatibility_response(vac_id, user_id, db)
                    except Exception as e_bld:
                        logger.warning(f"Could not attach compatibility to vacancy {vac_id}: {e_bld}")
                vacancy_data = vacancy_resp.model_dump(mode="json")

            task.status = "completed"
            task.stage = "completed"
            task.updated_at = time.time()

            async with self.redis.pipeline(transaction=True) as pipe:
                pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                pipe.hincrby(STATS_KEY, "completed", 1)
                pipe.hincrby(f"{STATS_KEY}:{task.user_id}", "completed", 1)
                pipe.srem(AI_PROCESSING_SET, task_id)
                pipe.srem(f"linkedin:active:user:{task.user_id}", task_id)
                await pipe.execute()

            sync_db_queue_item(task_id, "completed", "completed", task.attempts, None, vac_id)
            total_rem = await self._calculate_total_remaining(user_id=task.user_id)
            logger.info(
                f"[Stage 2 - AI] Task {task.task_id} AI completed for '{vac_final_title}'. "
                f"Remaining tasks in pipeline: {total_rem}"
            )

            mercure_topic = f"vacancies:{task.user_id}" if task.user_id else "vacancies"
            await publish_mercure_event(
                event_type=EVENT_VACANCY_UPDATED,
                data={
                    "message_code": MSG_VACANCY_UPDATED,
                    "vacancy": vacancy_data,
                    "task_id": task.task_id,
                    "batch_id": task.batch_id,
                    "url": task.url,
                    "total_remaining": total_rem,
                },
                topic=mercure_topic,
            )

        except Exception as e:
            now = time.time()
            task.attempts += 1
            task.error = str(e)
            task.updated_at = now

            if task.attempts < MAX_TASK_ATTEMPTS:
                delay = self._retry_delay(task.attempts)
                task.status = "pending"
                task.next_retry_at = now + delay
                async with self.redis.pipeline(transaction=True) as pipe:
                    pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                    pipe.zadd(AI_RETRY_ZSET, {task_id: task.next_retry_at})
                    pipe.srem(AI_PROCESSING_SET, task_id)
                    await pipe.execute()
                sync_db_queue_item(task_id, "pending", active_stage, task.attempts, str(e), task.vacancy_id)
                logger.warning(
                    f"[Stage 2 - AI] Task {task_id} failed for {task.url} "
                    f"(attempt {task.attempts}/{MAX_TASK_ATTEMPTS}): {e}. Retrying in {delay}s"
                )
                return

            task.status = "failed"
            task.stage = "failed"
            task.next_retry_at = None
            task.updated_at = now

            async with self.redis.pipeline(transaction=True) as pipe:
                pipe.set(f"{TASK_KEY_PREFIX}{task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                pipe.hincrby(STATS_KEY, "failed", 1)
                pipe.hincrby(f"{STATS_KEY}:{task.user_id}", "failed", 1)
                pipe.zrem(AI_RETRY_ZSET, task_id)
                pipe.srem(AI_PROCESSING_SET, task_id)
                await pipe.execute()

            sync_db_queue_item(task_id, "failed", "failed", task.attempts, str(e), task.vacancy_id)

            total_rem = await self._calculate_total_remaining(user_id=task.user_id)
            logger.error(
                f"[Stage 2 - AI] Task {task.task_id} failed permanently for {task.url} "
                f"after {task.attempts} attempts: {e}",
                exc_info=True
            )

            try:
                import sentry_sdk
                with sentry_sdk.isolation_scope() as scope:
                    scope.set_tag("task_stage", active_stage)
                    scope.set_tag("permanent_failure", True)
                    scope.set_extra("task_id", task.task_id)
                    scope.set_extra("url", task.url)
                    scope.set_extra("user_id", task.user_id)
                    scope.set_extra("batch_id", task.batch_id)
                    scope.set_extra("vacancy_id", task.vacancy_id)
                    sentry_sdk.capture_exception(e)
            except Exception as sentry_err:
                logger.debug(f"Failed to report AI analysis failure to Sentry: {sentry_err}")

            mercure_topic = f"vacancies:{task.user_id}" if task.user_id else "vacancies"
            await publish_mercure_event(
                event_type=EVENT_TASK_FAILED,
                data={
                    "message_code": MSG_TASK_FAILED,
                    "error_code": ERR_AI_ANALYSIS_FAILED,
                    "task_id": task.task_id,
                    "batch_id": task.batch_id,
                    "url": task.url,
                    "vacancy_id": task.vacancy_id,
                    "total_remaining": total_rem,
                },
                topic=mercure_topic,
            )


    async def process_extension_result(self, task_id: str, scraped: dict) -> dict:
        raw = await self.redis.get(f"{TASK_KEY_PREFIX}{task_id}")
        if not raw:
            return {"status": "error", "message": "Task not found"}
            
        task = JobTask.from_dict(json.loads(raw))
        if not task.user_id:
            return {"status": "error", "message": "Queue task requires an owner"}
        if task.status != "pending_extension":
            return {"status": "already_processed"}
            
        await self.redis.lrem("queue:extension", 0, task_id)
        
        try:
                
            with SessionLocal() as db:
                job_id = scraped.get("job_id") or extract_job_id(task.url)
                existing = None
                if task.vacancy_id:
                    existing = db.query(Vacancy).filter(Vacancy.id == task.vacancy_id, Vacancy.user_id == task.user_id).first()
                if not existing and job_id:
                    existing = db.query(Vacancy).filter(Vacancy.job_id == job_id, Vacancy.user_id == task.user_id).first()
                if not existing:
                    existing = db.query(Vacancy).filter(Vacancy.url == task.url, Vacancy.user_id == task.user_id).first()

                initial_tags = list(task.default_tags)
                if existing:
                    if scraped.get("job_id"):
                        existing.job_id = scraped["job_id"]
                    if scraped.get("title") and not is_closed_bogus_title(scraped["title"]):
                        existing.title = scraped["title"][:1000]
                    if scraped.get("company") and scraped["company"] not in ("Unknown", "Unknown Company"):
                        existing.company = scraped["company"]
                    if scraped.get("company_url"):
                        existing.company_url = scraped["company_url"]
                    if scraped.get("location"):
                        existing.location = scraped["location"]
                    if scraped.get("city"):
                        existing.city = scraped["city"]
                    if scraped.get("country"):
                        existing.country = scraped["country"]
                    if scraped.get("description"):
                        existing.description = scraped["description"]
                    if scraped.get("company_info"):
                        existing.company_info = scraped["company_info"]

                    current_tags = set(existing.tags or [])
                    for t in initial_tags:
                        current_tags.add(t)
                    existing.tags = list(current_tags)

                    if scraped.get("salary_min") is not None:
                        existing.salary_min = scraped["salary_min"]
                    if scraped.get("salary_max") is not None:
                        existing.salary_max = scraped["salary_max"]
                    if scraped.get("salary_currency") is not None:
                        existing.salary_currency = scraped["salary_currency"]
                    if scraped.get("salary_period") is not None:
                        existing.salary_period = scraped["salary_period"]
                    if scraped.get("workplace_type"):
                        existing.workplace_type = scraped["workplace_type"]
                    if scraped.get("is_closed") is not None:
                        existing.is_closed = scraped["is_closed"]
                    elif is_closed_bogus_title(scraped.get("title")):
                        existing.is_closed = True
                    if scraped.get("source"):
                        existing.source = scraped["source"]

                    db.commit()
                    db.refresh(existing)
                    vacancy_data = VacancyResponse.model_validate(existing).model_dump(mode="json")
                    event_type = EVENT_VACANCY_UPDATED
                    msg_code = MSG_VACANCY_UPDATED
                else:
                    init_status = STATUS_NOT_CONTACTED
                    try:
                        from .main import get_user_initial_status
                        init_status = get_user_initial_status(db, task.user_id)
                    except Exception:
                        pass

                    new_title = scraped.get("title")
                    is_new_closed = bool(scraped.get("is_closed") or (new_title and is_closed_bogus_title(new_title)))
                    if not new_title or is_closed_bogus_title(new_title):
                        new_title = f"{scraped.get('company') or 'Job'} (Closed)" if is_new_closed else "Untitled Vacancy"

                    new_vacancy = Vacancy(
                        user_id=task.user_id,
                        url=task.url,
                        job_id=scraped.get("job_id"),
                        source=scraped.get("source"),
                        title=new_title[:1000],
                        company=scraped.get("company", "Unknown Company"),
                        company_url=scraped.get("company_url"),
                        company_info=scraped.get("company_info"),
                        location=scraped.get("location"),
                        city=scraped.get("city"),
                        country=scraped.get("country"),
                        description=scraped.get("description"),
                        salary_min=scraped.get("salary_min"),
                        salary_max=scraped.get("salary_max"),
                        salary_currency=scraped.get("salary_currency"),
                        salary_period=scraped.get("salary_period"),
                        workplace_type=scraped.get("workplace_type"),
                        is_closed=is_new_closed,
                        tags=initial_tags,
                        status=init_status
                    )
                    db.add(new_vacancy)
                    db.flush()
                    db.add(VacancyStatusHistory(
                        vacancy_id=new_vacancy.id,
                        from_status=None,
                        to_status=new_vacancy.status,
                        created_at=new_vacancy.created_at,
                    ))
                    db.commit()
                    db.refresh(new_vacancy)
                    task.vacancy_id = new_vacancy.id
                    vacancy_data = VacancyResponse.model_validate(new_vacancy).model_dump(mode="json")
                    event_type = EVENT_VACANCY_CREATED
                    msg_code = MSG_VACANCY_CREATED

            total_rem = await self._calculate_total_remaining(user_id=task.user_id)
            mercure_topic = f"vacancies:{task.user_id}" if task.user_id else "vacancies"
            await publish_mercure_event(
                event_type=event_type,
                data={
                    "message_code": msg_code,
                    "vacancy": vacancy_data,
                    "task_id": task.task_id,
                    "batch_id": task.batch_id,
                    "url": task.url,
                    "total_remaining": total_rem,
                },
                topic=mercure_topic,
            )
            
            task.stage = "ai_analysis"
            task.status = "pending"
            task.updated_at = time.time()
            sync_db_queue_item(task.task_id, "pending", "ai_analysis", task.attempts, None, task.vacancy_id)
            
            async with self.redis.pipeline(transaction=True) as pipe:
                pipe.set(f"{TASK_KEY_PREFIX}{task.task_id}", json.dumps(task.to_dict()), ex=TASK_TTL)
                pipe.rpush(AI_QUEUE_KEY, task.task_id)
                await pipe.execute()
                
            return {"status": "success", "vacancy_id": task.vacancy_id}
            
        except Exception as e:
            logger.error(f"process_extension_result failed for task {task_id}: {e}", exc_info=True)
            await self._fail_or_retry(task, e)
            return {"status": "error", "message": str(e)}


    async def enqueue_rate_update(self, source: str, target: str) -> str:
        """Enqueue an exchange rate update task between source and target currencies."""
        if not self.redis:
            raise RuntimeError("Redis broker is not connected")

        task_id = uuid.uuid4().hex[:10]
        payload = {
            "task_id": task_id,
            "source": source.strip().upper(),
            "target": target.strip().upper(),
            "amount": 100,
            "created_at": time.time(),
        }

        async with self.redis.pipeline(transaction=True) as pipe:
            pipe.set(f"{RATE_TASK_KEY_PREFIX}{task_id}", json.dumps(payload), ex=86400)
            pipe.rpush(RATES_QUEUE_KEY, task_id)
            await pipe.execute()

        logger.info(f"Enqueued exchange rate task {task_id}: {payload['source']} -> {payload['target']}")
        return task_id

    async def _rate_worker_loop(self):
        """Worker loop processing exchange rate update tasks."""
        logger.info("Exchange rate worker started loop")
        while self._running:
            try:
                item = await self.redis.blpop(RATES_QUEUE_KEY, timeout=1)
                if not item:
                    continue
                _, task_id = item
            except asyncio.CancelledError:
                break
            except Exception as e:
                if self._running:
                    logger.error(f"Rate worker error popping queue: {e}")
                    await asyncio.sleep(1)
                continue

            await self.redis.sadd(RATES_PROCESSING_SET, task_id)
            try:
                await self._process_rate_task(task_id)
            except Exception as e:
                logger.error(f"Rate worker uncaught error on task {task_id}: {e}", exc_info=True)
            finally:
                try:
                    await self.redis.srem(RATES_PROCESSING_SET, task_id)
                    await self.redis.delete(f"{RATE_TASK_KEY_PREFIX}{task_id}")
                except Exception:
                    pass

            # Pause between tasks to respect rate limits
            if self._running:
                await asyncio.sleep(10)

    async def _process_rate_task(self, task_id: str):
        """Execute one currency conversion of 100 units and store the resulting coefficient in DB."""
        raw = await self.redis.get(f"{RATE_TASK_KEY_PREFIX}{task_id}")
        if not raw:
            return

        data = json.loads(raw)
        source = data["source"]
        target = data["target"]
        amount = data.get("amount", 100)

        # If source and target are the same currency, coefficient is 1.0
        if source == target:
            coeff = 1.0
        else:
            api_key = os.getenv("ALLRATESTODAY_API_KEY")
            headers = {}
            if api_key:
                headers["Authorization"] = f"Bearer {api_key}"

            url = f"https://allratestoday.com/api/v1/rates?source={source}&target={target}&amount={amount}"
            from .safe_http import PublicWebClient

            async with PublicWebClient() as client:
                res = await client.get(url, headers=headers, timeout=15)
                res.raise_for_status()
                result_json = res.json()

            # Result format from allratestoday when amount is supplied:
            # {"from": {"currency": source, "amount": 100}, "to": {"currency": target, "amount": <val>}, "rate": <coeff>}
            if isinstance(result_json, dict) and "to" in result_json and "amount" in result_json["to"]:
                converted_amount = float(result_json["to"]["amount"])
                coeff = converted_amount / float(amount)
            elif isinstance(result_json, dict) and "rate" in result_json:
                coeff = float(result_json["rate"])
            elif isinstance(result_json, list) and len(result_json) > 0 and "rate" in result_json[0]:
                coeff = float(result_json[0]["rate"])
            else:
                raise ValueError(f"Unexpected response structure from rates API: {result_json}")

        # Save or update in database
        db = SessionLocal()
        try:
            record = db.query(ExchangeRate).filter(
                ExchangeRate.source_currency == source,
                ExchangeRate.target_currency == target,
            ).first()

            now = datetime.datetime.utcnow()
            if record:
                record.rate = coeff
                record.updated_at = now
            else:
                record = ExchangeRate(
                    source_currency=source,
                    target_currency=target,
                    rate=coeff,
                    updated_at=now,
                )
                db.add(record)
            db.commit()
            logger.info(f"Updated exchange rate {source} -> {target}: {coeff} (via 100 units)")
        finally:
            db.close()


# Global singleton instance with 1 scrape worker and 1 AI worker
queue_manager = RedisQueueManager(scrape_concurrency=1, ai_concurrency=1)
