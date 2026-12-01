<?php

namespace App\Services\Governance\Audit;

use App\Models\AgentDeployment;

/**
 * DWCA grading tables: composite weighting, certification and maturity levels with their labels, and the
 * remediation priority/recommendation for a failure. Pure functions, kept apart from the audit orchestrator.
 */
class DWCAGrading
{
    public static function computeCompositeScore(array $phaseScores): int
    {
        $weights = [0.15, 0.20, 0.20, 0.20, 0.10, 0.05, 0.05, 0.05];
        $weighted = 0.0;
        foreach ($phaseScores as $i => $score) {
            $weighted += $score * ($weights[$i] ?? 0.05);
        }

        return (int) round($weighted);
    }

    public static function resolveCertificationLevel(int $score): int
    {
        return match (true) {
            $score >= 95 => 6,
            $score >= 90 => 5,
            $score >= 80 => 4,
            $score >= 65 => 3,
            $score >= 50 => 2,
            default => 1,
        };
    }

    public static function certificationLabel(int $level): string
    {
        return match ($level) {
            6 => 'World Class Digital Workforce',
            5 => 'Enterprise Certified',
            4 => 'Enterprise Ready',
            3 => 'Production Ready',
            2 => 'Internal Use',
            default => 'Experimental',
        };
    }

    public static function resolveMaturityLevel(AgentDeployment $deployment, array $phase2, array $phase6, array $phase4): int
    {
        if ($phase4['score'] >= 90 && $phase6['score'] >= 90 && $phase2['score'] >= 90) {
            return in_array($deployment->deployment_mode, ['autonomous', 'executive_approval']) ? 7 : 6;
        }
        if ($phase6['score'] >= 80 && $phase2['score'] >= 80) {
            return 5;
        }
        if ($phase6['score'] >= 60) {
            return 4;
        }
        if ($phase2['checks']['has_assigned_skills'] ?? false) {
            return 3;
        }
        if (! empty($deployment->agent->skills)) {
            return 2;
        }

        return $deployment->agent_id ? 1 : 0;
    }

    public static function maturityLabel(int $level): string
    {
        return match ($level) {
            10 => 'Autonomous Business Unit',
            9 => 'Digital Executive',
            8 => 'Digital Department',
            7 => 'Self-Optimizing',
            6 => 'Enterprise Certified',
            5 => 'Autonomous',
            4 => 'Multi-agent Capable',
            3 => 'Governed',
            2 => 'Skills Executable',
            1 => 'Skills Defined',
            default => 'Registered Only',
        };
    }

    public static function collectFailures(array $phases): array
    {
        $failures = [];
        foreach ($phases as $phase) {
            foreach ($phase['failures'] ?? [] as $failure) {
                $failures[] = "[{$phase['phase']}] {$failure}";
            }
        }

        return $failures;
    }

    public static function remediationPriority(string $failure): int
    {
        return match (true) {
            str_contains($failure, 'security') || str_contains($failure, 'injection') => 1,
            str_contains($failure, 'governance') || str_contains($failure, 'audit') => 2,
            str_contains($failure, 'skill') || str_contains($failure, 'delusion') => 3,
            str_contains($failure, 'scorecard') => 4,
            default => 5,
        };
    }

    public static function remediationRecommendation(string $failure): string
    {
        return match (true) {
            str_contains($failure, 'has_assigned_skills') => 'Assign at least one skill via AssignSkillToDeploymentAction.',
            str_contains($failure, 'scorecard') => 'Run GenerateAgentScorecard::dispatch($deployment) to create initial scorecard.',
            str_contains($failure, 'confidence_threshold') => 'Set a confidence_threshold > 0 on the AgentDeployment record.',
            str_contains($failure, 'input_hash') => 'Upgrade platform to capture input_hash (SHA-256) in DecisionLog.',
            default => "Review and remediate: {$failure}",
        };
    }
}
