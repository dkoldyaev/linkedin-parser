import logging
import os
import re
import aiohttp
from .safe_http import validate_web_url, MAX_HTML_BYTES
from .parser_api_auth import auth_headers as parser_api_auth_headers
from typing import Any, Dict, Optional

from .parsers import registry

logger = logging.getLogger(__name__)

# Standalone parser-api (github.com/dkoldyaev/parser-api), v1 API with RS256 JWT
# (PARSER_CLIENT_PRIVATE_JWK). Without URL or key the local Python registry is used.
PARSER_API_URL = os.environ.get("PARSER_API_URL", "").rstrip("/")


def _parser_api_headers() -> Optional[Dict[str, str]]:
    if not PARSER_API_URL:
        return None
    try:
        headers = parser_api_auth_headers()
    except Exception as e:  # misconfigured key must not break parsing
        logger.error(f"Invalid PARSER_CLIENT_PRIVATE_JWK, parser-api disabled: {e}")
        return None
    if headers is None:
        logger.debug("PARSER_CLIENT_PRIVATE_JWK is not set, using local parser registry")
    return headers

def extract_job_id(url: str) -> Optional[str]:
    """Extract a job ID using regex (synchronous)."""
    if not url:
        return None

    # Try registry first (handles all specialized parsers: Habr, Avito, SuperJob, GeekJob, FL, etc.)
    jid = registry.extract_job_id(url)
    if jid:
        return jid
    
    # LinkedIn patterns fallback
    for pattern in [
        r"currentJobId=(\d+)",
        r"/jobs/view/(?:[a-zA-Z0-9\-_]+?-)?(\d+)",
        r"jobPosting:(\d+)",
        r"/(\d{9,12})(?:[/?&#]|$)",
    ]:
        m = re.search(pattern, url)
        if m:
            return m.group(1)

    # Upwork pattern fallback
    m = re.search(r"(~[a-zA-Z0-9]+)", url)
    if m:
        return m.group(1)

    # Generic numeric fallback for other sites
    m = re.search(r"/(\d+)(?:[/?&#]|$)", url)
    if m:
        return m.group(1)

    return None

async def normalize_url_async(url: str, html: Optional[str] = None) -> str:
    """Normalize a URL to its canonical form via parser-api or local registry."""
    if not url:
        return ""
    headers = _parser_api_headers()
    if headers:
        try:
            async with aiohttp.ClientSession(timeout=aiohttp.ClientTimeout(total=20)) as session:
                payload = {"url": url}
                if html:
                    payload["html"] = html
                async with session.post(f"{PARSER_API_URL}/api/v1/normalize", json=payload, headers=headers, timeout=aiohttp.ClientTimeout(total=5)) as resp:
                    if resp.status == 200:
                        data = await resp.json()
                        if data.get("url"):
                            return data["url"]
        except Exception as e:
            logger.debug(f"Parser API normalize unavailable ({e}), falling back to local registry")
    return registry.normalize_url(url, html=html)

def normalize_url(url: str, html: Optional[str] = None) -> str:
    """Synchronous normalization using local registry."""
    if not url:
        return ""
    return registry.normalize_url(url, html=html)

async def scrape_job(url: str, html: Optional[str] = None) -> Dict[str, Any]:
    """Parse a job posting using parser-api, with fallback to local parser registry."""
    # Ensure URL is canonicalized
    url = normalize_url(url, html=html)
    validate_web_url(url)
    if html and len(html.encode()) > MAX_HTML_BYTES:
        raise ValueError("Job HTML exceeds the 10 MiB limit")
    # parser-api is used for url+html only: url-only pages are fetched by the local registry
    # (e.g. LinkedIn guest API), as with the former parser-api service.
    headers = _parser_api_headers() if html else None
    if headers:
        try:
            async with aiohttp.ClientSession(timeout=aiohttp.ClientTimeout(total=20)) as session:
                payload = {"url": url, "html": html}
                async with session.post(f"{PARSER_API_URL}/api/v1/parse", json=payload, headers=headers) as resp:
                    if resp.status == 200:
                        data = (await resp.json()).get("vacancy") or {}
                        if data.get("source"):
                            if not data.get("url"):
                                data["url"] = url
                            return data
                        logger.warning("Parser API returned no source (stub?), falling back to local registry")
                    else:
                        text = await resp.text()
                        logger.warning(f"Parser API returned {resp.status}: {text}")
        except Exception as e:
            logger.warning(f"Parser API unavailable ({e}), falling back to local registry")

    return await registry.parse(url, html=html)

# Provide shims for backwards compatibility
async def scrape_linkedin_job(url: str, html: Optional[str] = None) -> Dict[str, Any]:
    return await scrape_job(url, html)

async def scrape_upwork_job(url: str, html: Optional[str] = None) -> Dict[str, Any]:
    return await scrape_job(url, html)

async def scrape_universal_job(url: str, html: Optional[str] = None) -> Dict[str, Any]:
    return await scrape_job(url, html)

# Backward-compatible helper re-exports
from .parsers.linkedin import (
    _extract_is_closed as extract_is_closed_from_soup,
    _extract_salary as extract_salary_from_soup,
    _extract_workplace as extract_workplace_type_from_soup,
    _normalize_workplace as normalize_workplace_type,
)
