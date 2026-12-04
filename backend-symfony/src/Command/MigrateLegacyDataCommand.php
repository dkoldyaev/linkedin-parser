<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Copies data from the legacy Python/SQLAlchemy database (branch main, before the Symfony merge)
 * into the Symfony database, preserving primary keys so URLs, API keys and references keep working.
 *
 * Source: SQLite (`sqlite:////abs/path/linkedin_tracker.db`) or PostgreSQL (`postgresql://user:pass@host:5432/db`).
 * The copy runs in one transaction on the target; identity sequences are advanced afterwards.
 * Legacy-only data with no Symfony counterpart is reported, not silently dropped:
 * users.google_id, adapted_cv_versions (the latest adapted CV stays on the analysis),
 * user_llm_token_usage.operation, processing_queue_items.normalized_url / max_attempts.
 */
#[AsCommand(
    name: 'app:migrate-legacy-data',
    description: 'Copy the legacy (main branch, Python) database into the Symfony database, preserving IDs.'
)]
class MigrateLegacyDataCommand extends Command
{
    /** Copy order respects foreign keys. */
    private const TABLES = [
        'users', 'user_feature_flags', 'user_settings', 'settings', 'vacancies', 'vacancy_status_history',
        'approved_cvs', 'vacancy_cv_analyses', 'api_keys', 'user_llm_token_usage', 'exchange_rates',
        'processing_queue_items',
    ];

    private const UNMIGRATED_TABLES = ['adapted_cv_versions'];

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('legacy-dsn', null, InputOption::VALUE_REQUIRED, 'Legacy DB: sqlite:////abs/path/file.db or postgresql://user:pass@host:5432/db')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Read and transform everything, then roll back')
            ->addOption('purge-target', null, InputOption::VALUE_NONE, 'Delete ALL existing rows in the target tables before copying');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dsn = trim((string)$input->getOption('legacy-dsn'));
        if ($dsn === '') {
            $io->error('The --legacy-dsn option is required.');
            return Command::FAILURE;
        }
        $dryRun = (bool)$input->getOption('dry-run');

        $legacy = self::connect($dsn);
        $target = $this->entityManager->getConnection();
        $legacyTables = $legacy->createSchemaManager()->listTableNames();
        $targetTables = $target->createSchemaManager()->listTableNames();
        $io->title('Legacy -> Symfony data migration' . ($dryRun ? ' (dry run)' : ''));
        $io->text('Legacy tables: ' . implode(', ', $legacyTables));

        $tables = array_values(array_filter(self::TABLES, static fn(string $t): bool => in_array($t, $legacyTables, true) && in_array($t, $targetTables, true)));

        if (!$input->getOption('purge-target')) {
            $nonEmpty = array_values(array_filter($tables, static fn(string $t): bool => (int)$target->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $target->quoteIdentifier($t))) > 0));
            if ($nonEmpty !== []) {
                $io->error(sprintf('Target tables are not empty: %s. Use a fresh database or pass --purge-target.', implode(', ', $nonEmpty)));
                return Command::FAILURE;
            }
        }

        $notes = [];
        $counts = [];
        $target->beginTransaction();
        try {
            if ($input->getOption('purge-target')) {
                foreach (array_reverse(array_merge($tables, ['refresh_tokens'])) as $t) {
                    if (in_array($t, $targetTables, true)) {
                        $target->executeStatement(sprintf('DELETE FROM %s', $target->quoteIdentifier($t)));
                    }
                }
            }

            $userIds = [];
            $vacancyIds = [];
            $analysisIds = [];
            foreach ($tables as $table) {
                $rows = $legacy->fetchAllAssociative(sprintf('SELECT * FROM %s ORDER BY 1', $legacy->quoteIdentifier($table)));
                $written = 0;
                foreach ($this->transform($table, $rows, $legacy, $legacyTables, $userIds, $vacancyIds, $notes) as $row) {
                    $this->insert($target, $table, $row);
                    $written++;
                    if ($table === 'users') {
                        $userIds[(int)$row['id']] = true;
                    } elseif ($table === 'vacancies') {
                        $vacancyIds[(int)$row['id']] = true;
                    } elseif ($table === 'vacancy_cv_analyses') {
                        $analysisIds[(int)$row['id']] = true;
                    }
                }
                $counts[] = [$table, count($rows), $written];
            }

            foreach (array_diff(array_intersect(self::TABLES, $legacyTables), $targetTables) as $t) {
                $n = (int)$legacy->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $legacy->quoteIdentifier($t)));
                if ($n === 0) {
                    continue;
                }
                $notes[] = $t === 'settings'
                    ? sprintf(
                        'settings: %d global row(s) not migrated (keys: %s); Symfony takes LLM provider/model/keys from env (LLM_PROVIDER, MISTRAL_*, GEMINI_*).',
                        $n,
                        implode(', ', $legacy->fetchFirstColumn('SELECT ' . $legacy->quoteIdentifier('key') . ' FROM settings ORDER BY 1'))
                    )
                    : sprintf('%s: %d row(s) not migrated (no such table in the target schema).', $t, $n);
            }

            foreach (self::UNMIGRATED_TABLES as $t) {
                if (in_array($t, $legacyTables, true)) {
                    $n = (int)$legacy->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $legacy->quoteIdentifier($t)));
                    if ($n > 0) {
                        $notes[] = sprintf('%s: %d row(s) not migrated (no Symfony table; the latest adapted CV is kept on each analysis).', $t, $n);
                    }
                }
            }

            if ($target->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                foreach ($tables as $t) {
                    if ($t === 'settings') {
                        continue;
                    }
                    $target->executeQuery(sprintf(
                        "SELECT setval(pg_get_serial_sequence('%s', 'id'), COALESCE((SELECT MAX(id) FROM %s), 0) + 1, false)",
                        $t,
                        $target->quoteIdentifier($t)
                    ));
                }
            }

            if ($dryRun) {
                $target->rollBack();
            } else {
                $target->commit();
            }
        } catch (Throwable $e) {
            $target->rollBack();
            $io->error('Migration failed, nothing was written: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $io->table(['table', 'legacy rows', 'written'], $counts);
        if ($notes !== []) {
            $io->section('Notes');
            $io->listing($notes);
        }
        $io->success($dryRun ? 'Dry run finished; the target was rolled back.' : 'Legacy data migrated.');
        return Command::SUCCESS;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $legacyTables
     * @param array<int, true> $userIds
     * @param array<int, true> $vacancyIds
     * @param list<string> $notes
     * @return iterable<array<string, mixed>>
     */
    private function transform(string $table, array $rows, Connection $legacy, array $legacyTables, array $userIds, array $vacancyIds, array &$notes): iterable
    {
        $now = date('Y-m-d H:i:s');
        $ownedByUser = static fn(array $r): bool => isset($userIds[(int)$r['user_id']]);

        switch ($table) {
            case 'users':
                $flagsByUser = $this->legacyFlagsByUser($legacy, $legacyTables, $rows);
                $withGoogleId = 0;
                foreach ($rows as $r) {
                    $isAdmin = in_array('admin', $flagsByUser[(int)$r['id']] ?? [], true);
                    $withGoogleId += !empty($r['google_id']) ? 1 : 0;
                    yield [
                        'id' => (int)$r['id'],
                        'email' => (string)$r['email'],
                        'password' => null,
                        'name' => self::str($r['name'] ?? null),
                        'avatar' => self::str($r['picture'] ?? null),
                        'is_admin' => $isAdmin,
                        'roles' => json_encode($isAdmin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER']),
                        'created_at' => self::ts($r['created_at'] ?? null) ?? $now,
                        'updated_at' => self::ts($r['updated_at'] ?? null) ?? self::ts($r['created_at'] ?? null) ?? $now,
                        'last_login_at' => self::ts($r['last_login_at'] ?? null),
                        'last_board_interaction_at' => self::ts($r['last_board_interaction_at'] ?? null),
                        'is_anonymous' => self::bool($r['is_anonymous'] ?? false),
                    ];
                }
                if ($withGoogleId > 0) {
                    $notes[] = sprintf('users.google_id dropped for %d user(s): Symfony matches Google sign-in by email.', $withGoogleId);
                }
                return;

            case 'user_feature_flags':
                // Flags live both in this table and in the legacy users.feature_flags JSON column: merge them.
                $seen = [];
                $maxId = 0;
                foreach ($rows as $r) {
                    $maxId = max($maxId, (int)$r['id']);
                    $key = (int)$r['user_id'] . '|' . $r['flag'];
                    if (!$ownedByUser($r) || isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    yield ['id' => (int)$r['id'], 'user_id' => (int)$r['user_id'], 'flag' => (string)$r['flag'], 'created_at' => self::ts($r['created_at'] ?? null) ?? $now];
                }
                foreach ($this->legacyFlagsByUser($legacy, $legacyTables, null, true) as $uid => $flags) {
                    foreach ($flags as $flag) {
                        $key = $uid . '|' . $flag;
                        if (!isset($userIds[$uid]) || isset($seen[$key])) {
                            continue;
                        }
                        $seen[$key] = true;
                        yield ['id' => ++$maxId, 'user_id' => $uid, 'flag' => $flag, 'created_at' => $now];
                    }
                }
                return;

            case 'user_settings':
                foreach ($rows as $r) {
                    if ($ownedByUser($r)) {
                        yield ['id' => (int)$r['id'], 'user_id' => (int)$r['user_id'], 'key' => (string)$r['key'], 'value' => self::str($r['value'] ?? null), 'updated_at' => self::ts($r['updated_at'] ?? null) ?? $now];
                    }
                }
                return;

            case 'settings':
                foreach ($rows as $r) {
                    yield ['key' => (string)$r['key'], 'value' => self::str($r['value'] ?? null), 'updated_at' => self::ts($r['updated_at'] ?? null) ?? $now];
                }
                return;

            case 'vacancies':
                foreach ($rows as $r) {
                    $uid = isset($r['user_id']) ? (int)$r['user_id'] : null;
                    yield [
                        'id' => (int)$r['id'],
                        'user_id' => $uid !== null && isset($userIds[$uid]) ? $uid : null,
                        'job_id' => self::str($r['job_id'] ?? null),
                        'url' => (string)$r['url'],
                        'title' => (string)($r['title'] ?? 'Untitled Vacancy'),
                        'company' => (string)($r['company'] ?? 'Unknown Company'),
                        'company_url' => self::str($r['company_url'] ?? null),
                        'company_info' => self::str($r['company_info'] ?? null),
                        'source' => self::str($r['source'] ?? null),
                        'location' => self::str($r['location'] ?? null),
                        'city' => self::str($r['city'] ?? null),
                        'country' => self::str($r['country'] ?? null),
                        'description' => self::str($r['description'] ?? null),
                        'workplace_type' => self::str($r['workplace_type'] ?? null),
                        'is_closed' => self::bool($r['is_closed'] ?? false),
                        'salary_min' => self::float($r['salary_min'] ?? null),
                        'salary_max' => self::float($r['salary_max'] ?? null),
                        'salary_currency' => self::str($r['salary_currency'] ?? null),
                        'salary_period' => self::str($r['salary_period'] ?? null),
                        'ai_summary' => self::str($r['ai_summary'] ?? null),
                        'tech_stack' => self::json($r['tech_stack'] ?? null, []),
                        'extracted_requirements' => self::json($r['extracted_requirements'] ?? null, null),
                        'match_score' => self::float($r['match_score'] ?? null),
                        'status' => (string)($r['status'] ?? 'not_contacted'),
                        'tags' => self::json($r['tags'] ?? null, []),
                        'notes' => self::str($r['notes'] ?? null),
                        'lane' => (int)($r['lane'] ?? 0),
                        'sort_order' => self::float($r['sort_order'] ?? null),
                        'created_at' => self::ts($r['created_at'] ?? null) ?? $now,
                        'updated_at' => self::ts($r['updated_at'] ?? null) ?? self::ts($r['created_at'] ?? null) ?? $now,
                    ];
                }
                return;

            case 'vacancy_status_history':
                $orphans = 0;
                foreach ($rows as $r) {
                    if (!isset($vacancyIds[(int)$r['vacancy_id']])) {
                        // SQLite did not enforce the FK: history of deleted vacancies survived there.
                        $orphans++;
                        continue;
                    }
                    $created = self::ts($r['created_at'] ?? null) ?? $now;
                    yield [
                        'id' => (int)$r['id'],
                        'vacancy_id' => (int)$r['vacancy_id'],
                        'from_status' => self::str($r['from_status'] ?? null),
                        'to_status' => (string)$r['to_status'],
                        'from_lane' => isset($r['from_lane']) ? (int)$r['from_lane'] : null,
                        'to_lane' => isset($r['to_lane']) ? (int)$r['to_lane'] : null,
                        'comment' => self::str($r['comment'] ?? null),
                        'created_at' => $created,
                        'updated_at' => self::ts($r['updated_at'] ?? null) ?? $created,
                    ];
                }
                if ($orphans > 0) {
                    $notes[] = sprintf('vacancy_status_history: %d orphan row(s) skipped (their vacancy no longer exists in the legacy DB).', $orphans);
                }
                return;

            case 'approved_cvs':
                foreach ($rows as $r) {
                    if (!$ownedByUser($r)) {
                        continue;
                    }
                    $created = self::ts($r['created_at'] ?? null) ?? $now;
                    yield [
                        'id' => (int)$r['id'],
                        'user_id' => (int)$r['user_id'],
                        'content' => (string)$r['content'],
                        'parsed_profile' => self::json($r['parsed_profile'] ?? null, null),
                        'revision' => (int)($r['revision'] ?? 1),
                        'approved_at' => self::ts($r['approved_at'] ?? null) ?? $created,
                        'created_at' => $created,
                        'updated_at' => self::ts($r['updated_at'] ?? null) ?? $created,
                    ];
                }
                return;

            case 'vacancy_cv_analyses':
                foreach ($rows as $r) {
                    if (!$ownedByUser($r) || !isset($vacancyIds[(int)$r['vacancy_id']])) {
                        continue;
                    }
                    $created = self::ts($r['created_at'] ?? null) ?? $now;
                    yield [
                        'id' => (int)$r['id'],
                        'user_id' => (int)$r['user_id'],
                        'vacancy_id' => (int)$r['vacancy_id'],
                        'cv_revision' => (int)$r['cv_revision'],
                        'scoring_policy_version' => (string)($r['scoring_policy_version'] ?? 'v1.0'),
                        'model_id' => (string)($r['model_id'] ?? 'legacy'),
                        'overall_score' => (float)($r['overall_score'] ?? 0),
                        'result' => self::json($r['result'] ?? null, []),
                        'adapted_cv' => self::json($r['adapted_cv'] ?? null, null),
                        'is_outdated' => self::bool($r['is_outdated'] ?? false),
                        'created_at' => $created,
                        'updated_at' => self::ts($r['updated_at'] ?? null) ?? $created,
                    ];
                }
                return;

            case 'api_keys':
                foreach ($rows as $r) {
                    if ($ownedByUser($r)) {
                        yield [
                            'id' => (int)$r['id'],
                            'user_id' => (int)$r['user_id'],
                            'key_hash' => (string)$r['key_hash'],
                            'name' => (string)($r['name'] ?? 'Default API Key'),
                            'prefix' => (string)($r['key_prefix'] ?? ''),
                            'created_at' => self::ts($r['created_at'] ?? null) ?? $now,
                            'last_used_at' => self::ts($r['last_used_at'] ?? null),
                            'request_count' => (int)($r['request_count'] ?? 0),
                        ];
                    }
                }
                return;

            case 'user_llm_token_usage':
                foreach ($rows as $r) {
                    if ($ownedByUser($r)) {
                        yield [
                            'id' => (int)$r['id'],
                            'user_id' => (int)$r['user_id'],
                            'provider' => (string)$r['provider'],
                            'model' => (string)($r['model'] ?? ''),
                            'prompt_tokens' => (int)($r['prompt_tokens'] ?? 0),
                            'completion_tokens' => (int)($r['completion_tokens'] ?? 0),
                            'total_tokens' => (int)($r['total_tokens'] ?? 0),
                            'created_at' => self::ts($r['created_at'] ?? null) ?? $now,
                        ];
                    }
                }
                return;

            case 'exchange_rates':
                foreach ($rows as $r) {
                    yield [
                        'id' => (int)$r['id'],
                        'source_currency' => (string)$r['source_currency'],
                        'target_currency' => (string)$r['target_currency'],
                        'rate' => (float)$r['rate'],
                        'updated_at' => self::ts($r['updated_at'] ?? null) ?? $now,
                    ];
                }
                return;

            case 'processing_queue_items':
                // The legacy worker is gone: unfinished items can never complete, so they are closed as cancelled.
                $closed = 0;
                foreach ($rows as $r) {
                    if (!$ownedByUser($r)) {
                        continue;
                    }
                    $status = (string)$r['status'];
                    $error = self::str($r['error'] ?? null);
                    if (in_array($status, ['pending', 'processing'], true)) {
                        $status = 'cancelled';
                        $error = trim(($error ?? '') . ' [closed by legacy migration: re-run the action in the new app]');
                        $closed++;
                    }
                    $vid = isset($r['vacancy_id']) ? (int)$r['vacancy_id'] : null;
                    yield [
                        'id' => (int)$r['id'],
                        'task_id' => (string)$r['task_id'],
                        'user_id' => (int)$r['user_id'],
                        'url' => (string)$r['url'],
                        'status' => $status,
                        'stage' => self::str($r['stage'] ?? null),
                        'attempts' => (int)($r['attempts'] ?? 0),
                        'priority' => 0,
                        'error' => $error,
                        'vacancy_id' => $vid !== null && isset($vacancyIds[$vid]) ? $vid : null,
                        'created_at' => self::ts($r['created_at'] ?? null) ?? $now,
                        'updated_at' => self::ts($r['updated_at'] ?? null) ?? $now,
                    ];
                }
                if ($closed > 0) {
                    $notes[] = sprintf('processing_queue_items: %d unfinished item(s) closed as cancelled.', $closed);
                }
                return;
        }
    }

    /**
     * Feature flags per legacy user, from user_feature_flags and the users.feature_flags JSON column.
     *
     * @param list<string> $legacyTables
     * @param list<array<string, mixed>>|null $userRows
     * @return array<int, list<string>>
     */
    private function legacyFlagsByUser(Connection $legacy, array $legacyTables, ?array $userRows, bool $jsonOnly = false): array
    {
        $flags = [];
        $userRows ??= $legacy->fetchAllAssociative('SELECT * FROM users');
        foreach ($userRows as $u) {
            $list = self::json($u['feature_flags'] ?? null, '[]');
            foreach ((array)json_decode((string)$list, true) as $f) {
                if (is_string($f) && $f !== '') {
                    $flags[(int)$u['id']][] = $f;
                }
            }
        }
        if (!$jsonOnly && in_array('user_feature_flags', $legacyTables, true)) {
            foreach ($legacy->fetchAllAssociative('SELECT user_id, flag FROM user_feature_flags') as $r) {
                $flags[(int)$r['user_id']][] = (string)$r['flag'];
            }
        }
        return array_map(static fn(array $l): array => array_values(array_unique($l)), $flags);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(Connection $target, string $table, array $row): void
    {
        $types = [];
        foreach ($row as $col => $value) {
            $types[$target->quoteIdentifier($col)] = is_bool($value) ? ParameterType::BOOLEAN : (is_int($value) ? ParameterType::INTEGER : ParameterType::STRING);
        }
        $quoted = [];
        foreach ($row as $col => $value) {
            $quoted[$target->quoteIdentifier($col)] = $value;
        }
        $target->insert($target->quoteIdentifier($table), $quoted, $types);
    }

    public static function connect(string $dsn): Connection
    {
        if (str_starts_with($dsn, 'sqlite:')) {
            $path = (string)preg_replace('#^sqlite:/*#', '/', $dsn);
            if (!is_file($path)) {
                throw new \InvalidArgumentException(sprintf('Legacy SQLite file not found: %s', $path));
            }
            return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        }
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql']))->parse($dsn);
        return DriverManager::getConnection($params);
    }

    private static function str(mixed $v): ?string
    {
        return $v === null ? null : (string)$v;
    }

    private static function float(mixed $v): ?float
    {
        return $v === null || $v === '' ? null : (float)$v;
    }

    private static function bool(mixed $v): bool
    {
        if (is_string($v)) {
            return in_array(strtolower($v), ['1', 't', 'true', 'yes'], true);
        }
        return (bool)$v;
    }

    private static function ts(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable((string)$v))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Normalize a legacy JSON value (SQLite text, PostgreSQL json/jsonb string, or already decoded) to JSON text.
     */
    private static function json(mixed $v, mixed $default): ?string
    {
        if ($v === null || $v === '') {
            return $default === null ? null : (is_string($default) ? $default : (string)json_encode($default));
        }
        if (is_string($v)) {
            $decoded = json_decode($v, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return (string)json_encode($decoded, JSON_UNESCAPED_UNICODE);
            }
            return $default === null ? null : (string)json_encode($default);
        }
        return (string)json_encode($v, JSON_UNESCAPED_UNICODE);
    }
}
