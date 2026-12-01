<?php

namespace App\Services\Governance\CustomerSuccess;

use App\Models\AgentSession;
use App\Models\AgentTask;
use App\Models\Organization;

/**
 * The four Customer Success dimension scorers (satisfaction 35, adoption 25, retention 25, feedback volume 15) and
 * the recommendations drawn from them. Each scorer writes its dimension into $dimensions and returns its points.
 */
class CustomerSuccessDimensions
{
    public function scoreSatisfaction(mixed $deploymentIds, mixed $since, array &$dimensions): float
    {
        if ($deploymentIds->isEmpty()) {
            $dimensions['user_satisfaction'] = ['score' => 25, 'avg_rating' => null, 'status' => 'no_data'];

            return 25;
        }

        $result = AgentTask::withoutGlobalScope('organization')
            ->whereIn('agent_deployment_id', $deploymentIds)
            ->whereNotNull('rated_at')
            ->where('rated_at', '>=', $since)
            ->selectRaw('AVG(user_rating) as avg_rating, COUNT(*) as rated_count')
            ->first();

        $avgRating = (float) ($result->avg_rating ?? 0);
        $ratedCount = (int) ($result->rated_count ?? 0);

        if ($ratedCount === 0) {
            $dimensions['user_satisfaction'] = ['score' => 25, 'avg_rating' => null, 'status' => 'no_ratings_yet'];

            return 25;
        }

        // Scale 1–5 stars to 0–35 points
        $points = round((($avgRating - 1) / 4) * 35, 2);

        $dimensions['user_satisfaction'] = [
            'score' => $points,
            'avg_rating' => round($avgRating, 2),
            'rated_count' => $ratedCount,
            'status' => $avgRating >= 4.5 ? 'excellent' : ($avgRating >= 3.5 ? 'good' : ($avgRating >= 2.5 ? 'average' : 'poor')),
        ];

        return $points;
    }

    public function scoreAdoption(mixed $deploymentIds, mixed $since, array &$dimensions): float
    {
        if ($deploymentIds->isEmpty()) {
            $dimensions['task_adoption'] = ['score' => 20, 'adoption_rate' => null, 'status' => 'no_data'];

            return 20;
        }

        $totalCompleted = AgentTask::withoutGlobalScope('organization')
            ->whereIn('agent_deployment_id', $deploymentIds)
            ->where('status', 'completed')
            ->where('created_at', '>=', $since)
            ->count();

        $ratedCount = AgentTask::withoutGlobalScope('organization')
            ->whereIn('agent_deployment_id', $deploymentIds)
            ->whereNotNull('rated_at')
            ->where('rated_at', '>=', $since)
            ->count();

        if ($totalCompleted === 0) {
            $dimensions['task_adoption'] = ['score' => 20, 'adoption_rate' => null, 'status' => 'no_tasks'];

            return 20;
        }

        $adoptionRate = ($ratedCount / $totalCompleted) * 100;

        $points = match (true) {
            $adoptionRate >= 50 => 25,   // 50%+ rating adoption = excellent engagement
            $adoptionRate >= 25 => 20,   // 25%+ = good
            $adoptionRate >= 10 => 14,   // 10%+ = acceptable
            $adoptionRate > 0 => 8,      // Some ratings
            default => 5,               // No ratings (no data penalty)
        };

        $dimensions['task_adoption'] = [
            'score' => $points,
            'adoption_rate' => round($adoptionRate, 2),
            'total_completed' => $totalCompleted,
            'rated_count' => $ratedCount,
            'status' => $adoptionRate >= 25 ? 'strong' : ($adoptionRate >= 10 ? 'adequate' : 'weak'),
        ];

        return $points;
    }

    public function scoreRetention(Organization $organization, mixed $since, array &$dimensions): float
    {
        // Count users with 2+ sessions (returning users = retention signal)
        $returningUsers = AgentSession::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->where('started_at', '>=', $since)
            ->selectRaw('user_id, COUNT(*) as session_count')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) >= 2')
            ->count();

        $totalUsers = AgentSession::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->where('started_at', '>=', $since)
            ->distinct('user_id')
            ->count('user_id');

        if ($totalUsers === 0) {
            $dimensions['session_retention'] = ['score' => 20, 'retention_rate' => null, 'status' => 'no_sessions'];

            return 20;
        }

        $retentionRate = ($returningUsers / $totalUsers) * 100;

        $points = match (true) {
            $retentionRate >= 70 => 25,  // 70%+ returning = excellent retention
            $retentionRate >= 50 => 21,  // 50%+ = good
            $retentionRate >= 30 => 16,  // 30%+ = adequate
            $retentionRate >= 10 => 10,  // 10%+ = low retention
            default => 5,               // <10% = poor retention
        };

        $dimensions['session_retention'] = [
            'score' => $points,
            'retention_rate' => round($retentionRate, 2),
            'returning_users' => $returningUsers,
            'total_users' => $totalUsers,
            'status' => $retentionRate >= 50 ? 'strong' : ($retentionRate >= 30 ? 'adequate' : 'weak'),
        ];

        return $points;
    }

    public function scoreFeedbackVolume(mixed $deploymentIds, mixed $since, array &$dimensions): float
    {
        if ($deploymentIds->isEmpty()) {
            $dimensions['feedback_volume'] = ['score' => 10, 'total_ratings' => 0, 'status' => 'no_data'];

            return 10;
        }

        $totalRatings = AgentTask::withoutGlobalScope('organization')
            ->whereIn('agent_deployment_id', $deploymentIds)
            ->whereNotNull('rated_at')
            ->where('rated_at', '>=', $since)
            ->count();

        $points = match (true) {
            $totalRatings >= 500 => 15,
            $totalRatings >= 100 => 13,
            $totalRatings >= 50 => 11,
            $totalRatings >= 10 => 8,
            $totalRatings >= 1 => 5,
            default => 3,
        };

        $dimensions['feedback_volume'] = [
            'score' => $points,
            'total_ratings' => $totalRatings,
            'status' => $totalRatings >= 100 ? 'rich' : ($totalRatings >= 10 ? 'adequate' : 'sparse'),
        ];

        return $points;
    }

    public function buildRecommendations(array $dimensions): array
    {
        $recs = [];

        if (($dimensions['user_satisfaction']['avg_rating'] ?? 5) < 3.5) {
            $recs[] = 'Average satisfaction below 3.5 — review agent response quality and escalation paths';
        }

        if (($dimensions['task_adoption']['adoption_rate'] ?? 100) < 10) {
            $recs[] = 'Task rating adoption below 10% — add in-app prompts to collect feedback post-task';
        }

        if (($dimensions['session_retention']['retention_rate'] ?? 100) < 30) {
            $recs[] = 'Session retention below 30% — improve agent onboarding and response quality';
        }

        if (($dimensions['feedback_volume']['total_ratings'] ?? 999) < 10) {
            $recs[] = 'Low feedback volume — enable task rating UI and notify users to rate completed tasks';
        }

        return $recs;
    }
}
