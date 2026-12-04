<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Command\MigrateLegacyDataCommand;
use App\Tests\Support\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Legacy (main branch, Python/SQLAlchemy) SQLite database -> Symfony database.
 */
class MigrateLegacyDataE2ETest extends ApiTestCase
{
    private string $legacyPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->legacyPath = sys_get_temp_dir() . '/legacy_' . bin2hex(random_bytes(4)) . '.db';
        $this->buildLegacyDatabase($this->legacyPath);
    }

    protected function tearDown(): void
    {
        @unlink($this->legacyPath);
        parent::tearDown();
    }

    public function testRefusesNonEmptyTargetWithoutPurge(): void
    {
        $tester = $this->runCommand([]);
        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('not empty', $tester->getDisplay());
    }

    public function testDryRunWritesNothing(): void
    {
        $before = (int)$this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM users');
        $tester = $this->runCommand(['--purge-target' => true, '--dry-run' => true]);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame($before, (int)$this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM users'));
    }

    public function testCopiesLegacyDataPreservingIds(): void
    {
        $tester = $this->runCommand(['--purge-target' => true]);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('adapted_cv_versions: 1 row(s) not migrated', $display);
        $this->assertStringContainsString('1 unfinished item(s) closed as cancelled', $display);
        $this->assertStringContainsString('vacancy_status_history: 1 orphan row(s) skipped', $display);
        $this->assertStringContainsString('settings: 1 global row(s) not migrated (keys: llm_provider)', $display);

        $db = $this->entityManager->getConnection();

        $admin = $db->fetchAssociative('SELECT * FROM users WHERE id = 7');
        $this->assertSame('admin@example.com', $admin['email']);
        $this->assertSame('https://pics/a.png', $admin['avatar']);
        $this->assertTrue((bool)$admin['is_admin']);
        $this->assertSame(['ROLE_USER', 'ROLE_ADMIN'], json_decode($admin['roles'], true));
        $this->assertFalse((bool)$db->fetchOne('SELECT is_admin FROM users WHERE id = 9'));

        // flags from the table and from the users.feature_flags JSON column, without duplicates
        $flags = $db->fetchFirstColumn('SELECT flag FROM user_feature_flags WHERE user_id = 7 ORDER BY flag');
        $this->assertSame(['admin', 'api_access'], $flags);

        $vacancy = $db->fetchAssociative('SELECT * FROM vacancies WHERE id = 42');
        $this->assertSame(7, (int)$vacancy['user_id']);
        $this->assertSame(['Python', 'Docker'], json_decode($vacancy['tech_stack'], true));
        $this->assertSame([], json_decode($vacancy['tags'], true));
        $this->assertSame(71.5, (float)$vacancy['match_score']);
        $this->assertTrue((bool)$vacancy['is_closed']);

        $this->assertSame('interview', $db->fetchOne('SELECT to_status FROM vacancy_status_history WHERE id = 3'));
        $this->assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) FROM vacancy_status_history WHERE id = 4'));
        $this->assertSame(2, (int)$db->fetchOne('SELECT revision FROM approved_cvs WHERE user_id = 7'));
        $this->assertSame('ak_abc', $db->fetchOne('SELECT prefix FROM api_keys WHERE id = 5'));
        $this->assertSame('cancelled', $db->fetchOne("SELECT status FROM processing_queue_items WHERE task_id = 't-pending'"));
        $this->assertSame('completed', $db->fetchOne("SELECT status FROM processing_queue_items WHERE task_id = 't-done'"));
        $this->assertSame('dark', $db->fetchOne("SELECT value FROM user_settings WHERE user_id = 7 AND \"key\" = 'theme'"));

        // The legacy analysis is served unchanged by the compatibility API
        $this->authenticateClientAs($this->client, 'admin@example.com', 'Admin');
        $this->client->request('GET', '/api/v2/vacancies/42/compatibility');
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $compat = $this->parseJsonResponse($this->client->getResponse());
        $this->assertSame(71.5, (float)$compat['overall_score']);
        $this->assertSame('Legacy summary', $compat['summary']);
        $this->assertSame('Python', $compat['matched_requirements'][0]['requirement']);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCommand(array $options): CommandTester
    {
        $application = new Application(static::$kernel);
        $tester = new CommandTester($application->find('app:migrate-legacy-data'));
        $tester->execute(['--legacy-dsn' => 'sqlite:///' . ltrim($this->legacyPath, '/')] + $options);
        return $tester;
    }

    private function buildLegacyDatabase(string $path): void
    {
        touch($path);
        $db = MigrateLegacyDataCommand::connect('sqlite:///' . ltrim($path, '/'));
        $ddl = [
            'CREATE TABLE users (id INTEGER PRIMARY KEY, google_id VARCHAR(128) NOT NULL, email VARCHAR(256) NOT NULL, name VARCHAR(256) NOT NULL, picture VARCHAR(1024), created_at DATETIME, updated_at DATETIME, last_login_at DATETIME, last_board_interaction_at DATETIME, is_anonymous BOOLEAN NOT NULL, feature_flags JSON)',
            'CREATE TABLE user_feature_flags (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, flag VARCHAR(64) NOT NULL, created_at DATETIME)',
            'CREATE TABLE user_settings (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, "key" VARCHAR(128) NOT NULL, value TEXT, updated_at DATETIME)',
            'CREATE TABLE vacancies (id INTEGER PRIMARY KEY, user_id INTEGER, job_id VARCHAR(64), url VARCHAR(1024) NOT NULL, title VARCHAR(256) NOT NULL, company VARCHAR(256) NOT NULL, company_url VARCHAR(1024), company_info TEXT, source VARCHAR(64), location VARCHAR(256), city VARCHAR(128), country VARCHAR(128), description TEXT, workplace_type VARCHAR(32), is_closed BOOLEAN NOT NULL, salary_min FLOAT, salary_max FLOAT, salary_currency VARCHAR(16), salary_period VARCHAR(32), ai_summary TEXT, tech_stack JSON, extracted_requirements JSON, match_score FLOAT, status VARCHAR(64) NOT NULL, tags JSON, notes TEXT, lane INTEGER NOT NULL DEFAULT 0, sort_order FLOAT, created_at DATETIME, updated_at DATETIME)',
            'CREATE TABLE vacancy_status_history (id INTEGER PRIMARY KEY, vacancy_id INTEGER NOT NULL, from_status VARCHAR(64), to_status VARCHAR(64) NOT NULL, from_lane INTEGER, to_lane INTEGER, comment TEXT, created_at DATETIME, updated_at DATETIME)',
            'CREATE TABLE approved_cvs (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, content TEXT NOT NULL, parsed_profile JSON, revision INTEGER NOT NULL, approved_at DATETIME NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL)',
            'CREATE TABLE vacancy_cv_analyses (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, vacancy_id INTEGER NOT NULL, cv_revision INTEGER NOT NULL, scoring_policy_version VARCHAR(32) NOT NULL, model_id VARCHAR(128) NOT NULL, overall_score FLOAT NOT NULL, result JSON NOT NULL, adapted_cv JSON, is_outdated BOOLEAN NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL)',
            'CREATE TABLE adapted_cv_versions (id INTEGER PRIMARY KEY, analysis_id INTEGER NOT NULL, version_number INTEGER NOT NULL, adapted_cv JSON NOT NULL, user_comment TEXT, parent_version_id INTEGER, created_at DATETIME NOT NULL)',
            'CREATE TABLE api_keys (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, name VARCHAR(128) NOT NULL, key_hash VARCHAR(64) NOT NULL, key_prefix VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME, request_count INTEGER NOT NULL DEFAULT 0)',
            'CREATE TABLE user_llm_token_usage (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, provider VARCHAR(32) NOT NULL, model VARCHAR(64), operation VARCHAR(64) NOT NULL, prompt_tokens INTEGER NOT NULL, completion_tokens INTEGER NOT NULL, total_tokens INTEGER NOT NULL, created_at DATETIME NOT NULL)',
            'CREATE TABLE settings ("key" VARCHAR(128) PRIMARY KEY, value TEXT, updated_at DATETIME)',
            'CREATE TABLE exchange_rates (id INTEGER PRIMARY KEY, source_currency VARCHAR(16) NOT NULL, target_currency VARCHAR(16) NOT NULL, rate FLOAT NOT NULL, updated_at DATETIME)',
            'CREATE TABLE processing_queue_items (id INTEGER PRIMARY KEY, task_id VARCHAR(64) NOT NULL, user_id INTEGER NOT NULL, url VARCHAR(2048) NOT NULL, normalized_url VARCHAR(2048) NOT NULL, status VARCHAR(32) NOT NULL, stage VARCHAR(32) NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 4, error TEXT, vacancy_id INTEGER, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL)',
        ];
        foreach ($ddl as $sql) {
            $db->executeStatement($sql);
        }
        $ts = '2026-11-01 10:00:00.123456';
        $db->insert('users', ['id' => 7, 'google_id' => 'g-7', 'email' => 'admin@example.com', 'name' => 'Admin', 'picture' => 'https://pics/a.png', 'created_at' => $ts, 'updated_at' => $ts, 'is_anonymous' => 0, 'feature_flags' => '["admin", "api_access"]']);
        $db->insert('users', ['id' => 9, 'google_id' => 'g-9', 'email' => 'user@example.com', 'name' => '', 'created_at' => $ts, 'updated_at' => null, 'is_anonymous' => 0, 'feature_flags' => '[]']);
        $db->insert('user_feature_flags', ['id' => 1, 'user_id' => 7, 'flag' => 'admin', 'created_at' => $ts]);
        $db->insert('user_settings', ['id' => 1, 'user_id' => 7, '"key"' => 'theme', 'value' => 'dark', 'updated_at' => $ts]);
        $db->insert('vacancies', ['id' => 42, 'user_id' => 7, 'url' => 'https://example.com/42', 'title' => 'Backend', 'company' => 'Initech', 'is_closed' => 1, 'tech_stack' => '["Python", "Docker"]', 'tags' => null, 'match_score' => 71.5, 'status' => 'interview', 'lane' => 1, 'description' => 'Python developer', 'created_at' => $ts, 'updated_at' => $ts]);
        $db->insert('vacancy_status_history', ['id' => 3, 'vacancy_id' => 42, 'from_status' => 'not_contacted', 'to_status' => 'interview', 'created_at' => $ts, 'updated_at' => null]);
        // SQLite did not enforce FKs: history of a deleted vacancy
        $db->insert('vacancy_status_history', ['id' => 4, 'vacancy_id' => 999, 'from_status' => null, 'to_status' => 'not_contacted', 'created_at' => $ts, 'updated_at' => null]);
        $db->insert('settings', ['"key"' => 'llm_provider', 'value' => 'mistral', 'updated_at' => $ts]);
        $db->insert('approved_cvs', ['id' => 1, 'user_id' => 7, 'content' => 'CV text', 'revision' => 2, 'approved_at' => $ts, 'created_at' => $ts, 'updated_at' => $ts]);
        $db->insert('vacancy_cv_analyses', ['id' => 11, 'user_id' => 7, 'vacancy_id' => 42, 'cv_revision' => 2, 'scoring_policy_version' => 'v1.0', 'model_id' => 'mistral', 'overall_score' => 71.5, 'result' => '{"summary": "Legacy summary", "matchedRequirements": [{"requirement": "Python", "evidence": "CV"}]}', 'is_outdated' => 0, 'created_at' => $ts, 'updated_at' => $ts]);
        $db->insert('adapted_cv_versions', ['id' => 1, 'analysis_id' => 11, 'version_number' => 1, 'adapted_cv' => '{}', 'created_at' => $ts]);
        $db->insert('api_keys', ['id' => 5, 'user_id' => 7, 'name' => 'Key', 'key_hash' => str_repeat('a', 64), 'key_prefix' => 'ak_abc', 'created_at' => $ts, 'request_count' => 3]);
        $db->insert('user_llm_token_usage', ['id' => 1, 'user_id' => 7, 'provider' => 'mistral', 'model' => 'm', 'operation' => 'vacancy_summary', 'prompt_tokens' => 1, 'completion_tokens' => 2, 'total_tokens' => 3, 'created_at' => $ts]);
        $db->insert('exchange_rates', ['id' => 1, 'source_currency' => 'USD', 'target_currency' => 'EUR', 'rate' => 0.9, 'updated_at' => $ts]);
        $db->insert('processing_queue_items', ['id' => 1, 'task_id' => 't-pending', 'user_id' => 7, 'url' => 'u', 'normalized_url' => 'u', 'status' => 'pending', 'stage' => 'queued', 'created_at' => $ts, 'updated_at' => $ts]);
        $db->insert('processing_queue_items', ['id' => 2, 'task_id' => 't-done', 'user_id' => 7, 'url' => 'u2', 'normalized_url' => 'u2', 'status' => 'completed', 'stage' => 'completed', 'vacancy_id' => 42, 'created_at' => $ts, 'updated_at' => $ts]);
        $db->close();
    }
}
