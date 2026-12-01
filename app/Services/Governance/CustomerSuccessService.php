<?php

namespace App\Services\Governance;

use App\Models\AgentDeployment;
use App\Models\Organization;
use App\Services\Governance\CustomerSuccess\CustomerSuccessDimensions;
use Illuminate\Support\Facades\Cache;

/**
 * CustomerSuccessService
 *
 * Computes the Customer Success Intelligence domain score (0–100) for MEGA V2.
 *
 * Dimensions:
 *  - User Satisfaction (35)  — average task star rating (1–5 → 0–35)
 *  - Task Adoption Rate (25) — ratio of rated tasks to total completed tasks
 *  - Session Retention (25)  — repeat sessions per user (loyalty signal)
 *  - Feedback Volume (15)    — number of rated tasks (data richness signal)
 *
 * MEGA V2 Domain: Business Intelligence → Customer Success (weight: 2%)
 * Target: 80+ (production baseline); 95+ = exceptional customer satisfaction
 */
class CustomerSuccessService
{
    private const CACHE_TTL = 1800; // 30 minutes

    private const LOOKBACK_DAYS = 30;

    public function __construct(
        private readonly CustomerSuccessDimensions $dimensions = new CustomerSuccessDimensions,
    ) {}

    /**
     * Calculate the customer success score for an organization.
     *
     * @return array{score: float, dimensions: array, recommendations: array}
     */
    public function calculate(Organization $organization): array
    {
        $cacheKey = "customer_success:{$organization->id}";

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($organization) {
            return $this->compute($organization);
        });
    }

    /**
     * Invalidate the cached score (call after new ratings or session data).
     */
    public function invalidate(Organization $organization): void
    {
        Cache::forget("customer_success:{$organization->id}");
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Core computation
    // ──────────────────────────────────────────────────────────────────────────

    private function compute(Organization $organization): array
    {
        $since = now()->subDays(self::LOOKBACK_DAYS);

        $deploymentIds = AgentDeployment::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->pluck('id');

        $dimensions = [];
        $score = 0;

        // ── User Satisfaction (35 pts) ────────────────────────────────────────
        $satisfactionScore = $this->dimensions->scoreSatisfaction($deploymentIds, $since, $dimensions);
        $score += $satisfactionScore;

        // ── Task Adoption Rate (25 pts) ────────────────────────────────────────
        $adoptionScore = $this->dimensions->scoreAdoption($deploymentIds, $since, $dimensions);
        $score += $adoptionScore;

        // ── Session Retention (25 pts) ────────────────────────────────────────
        $retentionScore = $this->dimensions->scoreRetention($organization, $since, $dimensions);
        $score += $retentionScore;

        // ── Feedback Volume (15 pts) ──────────────────────────────────────────
        $volumeScore = $this->dimensions->scoreFeedbackVolume($deploymentIds, $since, $dimensions);
        $score += $volumeScore;

        return [
            'score' => min(100, round($score, 2)),
            'dimensions' => $dimensions,
            'recommendations' => $this->dimensions->buildRecommendations($dimensions),
        ];
    }
}
