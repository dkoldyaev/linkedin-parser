<?php

declare(strict_types=1);

namespace App\Service\Scoring;

/**
 * Projects a scoring-api report (schema v3.1) onto the compatibility view the SPA renders
 * (summary, matchedRequirements, missingRequirements, criticalGaps, seniorityAssessment, recommendations).
 * The full report is kept under "scoringReport" so nothing is lost.
 */
class ScoringReportMapper
{
    private const SEVERITY_BY_CRITICALITY = [
        'Критичная' => 'critical',
        'Высокая' => 'high',
        'Средняя' => 'medium',
        'Низкая' => 'low',
    ];

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public function toAnalysisResult(array $report, string $language, string $scoringTaskId): array
    {
        $lang = $language === 'en' ? 'en' : 'ru';
        $decision = is_array($report['decision'] ?? null) ? $report['decision'] : [];
        $score = $this->overallScore($report);

        return [
            'source' => 'scoring-api',
            'scoringTaskId' => $scoringTaskId,
            'schemaVersion' => (string)($report['schema_version'] ?? ''),
            'verdict' => $this->text($decision['verdict'] ?? null, $lang),
            'verdictCode' => $decision['verdict_code'] ?? null,
            'overallEligibility' => $decision['overall_eligibility'] ?? null,
            'technicalScore' => $decision['technical_score'] ?? null,
            'overallScore' => $score,
            'calculatedScore' => $score,
            'summary' => $this->text($decision['summary'] ?? null, $lang),
            'seniorityAssessment' => $this->seniority($report, $lang),
            'matchedRequirements' => $this->matched($report, $lang),
            'missingRequirements' => $this->missing($report, $lang),
            'criticalGaps' => $this->criticalGaps($report, $lang),
            'recommendations' => $this->recommendations($report, $lang),
            'recommendationsEn' => $this->recommendations($report, 'en'),
            'scoringReport' => $report,
        ];
    }

    /**
     * @param array<string, mixed> $report
     */
    public function overallScore(array $report): float
    {
        $decision = is_array($report['decision'] ?? null) ? $report['decision'] : [];
        $score = $decision['overall_score'] ?? null;
        return is_numeric($score) ? (float)$score : 0.0;
    }

    /**
     * @param array<string, mixed> $report
     * @return array{status: string, comment: string}|null
     */
    private function seniority(array $report, string $lang): ?array
    {
        foreach ($this->list($report['requirements'] ?? null) as $req) {
            if (($req['requirement']['category'] ?? null) !== 'seniority') {
                continue;
            }
            $assessment = is_array($req['assessment'] ?? null) ? $req['assessment'] : [];
            $status = (string)($assessment['status'] ?? 'not_found');
            $comment = $this->text($assessment['gap_note'] ?? null, $lang);
            if ($comment === '') {
                $comment = (string)($assessment['related_fact'] ?? '');
            }
            return [
                'status' => match ($status) {
                    'matched' => 'matched',
                    'partial', 'implied', 'analog' => 'partially_matched',
                    default => 'not_matched',
                },
                'comment' => $comment,
            ];
        }
        return null;
    }

    /**
     * @param array<string, mixed> $report
     * @return list<array<string, string>>
     */
    private function matched(array $report, string $lang): array
    {
        $out = [];
        foreach ($this->list($report['confirmed_strengths'] ?? null) as $item) {
            $quotes = [];
            foreach ($this->list($item['evidence'] ?? null) as $ev) {
                $quote = trim((string)($ev['quote'] ?? ''));
                if ($quote === '') {
                    continue;
                }
                $company = trim((string)($ev['company'] ?? ''));
                $quotes[] = $company !== '' ? sprintf('«%s» (%s)', $quote, $company) : sprintf('«%s»', $quote);
            }
            $name = (string)($item['name'] ?? '');
            $out[] = [
                'requirement' => $name,
                'requirementEn' => $name,
                'evidence' => implode("\n", $quotes),
                'evidenceEn' => implode("\n", $quotes),
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $report
     * @return list<array<string, string>>
     */
    private function missing(array $report, string $lang): array
    {
        $out = [];
        foreach ($this->list($report['unconfirmed_gaps'] ?? null) as $item) {
            $out[] = [
                'requirement' => $this->text($item['title'] ?? null, $lang) ?: (string)($item['name'] ?? ''),
                'requirementEn' => $this->text($item['title'] ?? null, 'en') ?: (string)($item['name'] ?? ''),
                'severity' => self::SEVERITY_BY_CRITICALITY[(string)($item['criticality'] ?? '')] ?? 'low',
                'reason' => $this->text($item['description'] ?? null, $lang),
                'reasonEn' => $this->text($item['description'] ?? null, 'en'),
            ];
        }
        return $out;
    }

    /**
     * Explicit contradictions first, then eligibility conditions that only need confirmation.
     *
     * @param array<string, mixed> $report
     * @return list<array<string, string>>
     */
    private function criticalGaps(array $report, string $lang): array
    {
        $out = [];
        $blocks = [
            'critical_obstacles' => ['ru' => 'Противоречие', 'en' => 'Contradiction'],
            'eligibility_checks' => ['ru' => 'Нужно подтвердить', 'en' => 'Needs confirmation'],
        ];
        foreach ($blocks as $block => $impact) {
            foreach ($this->list($report[$block] ?? null) as $item) {
                $reason = $this->text($item['description'] ?? null, $lang);
                $question = $this->text($item['question'] ?? null, $lang);
                $out[] = [
                    'requirement' => $this->text($item['title'] ?? null, $lang) ?: (string)($item['name'] ?? ''),
                    'requirementEn' => $this->text($item['title'] ?? null, 'en') ?: (string)($item['name'] ?? ''),
                    'impact' => $impact[$lang],
                    'reason' => $question !== '' ? $reason . "\n" . $question : $reason,
                    'reasonEn' => $this->text($item['description'] ?? null, 'en'),
                ];
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private function recommendations(array $report, string $lang): array
    {
        $out = [];
        foreach ($this->list($report['recommendations'] ?? null) as $rec) {
            $action = $this->text($rec['action'] ?? null, $lang);
            if ($action !== '') {
                $out[] = $action;
            }
        }
        return $out;
    }

    private function text(mixed $bilingual, string $lang): string
    {
        if (is_string($bilingual)) {
            return trim($bilingual);
        }
        if (!is_array($bilingual)) {
            return '';
        }
        $value = $bilingual[$lang] ?? ($bilingual['ru'] ?? ($bilingual['en'] ?? ''));
        return is_string($value) ? trim($value) : '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_filter($value, 'is_array'));
    }
}
