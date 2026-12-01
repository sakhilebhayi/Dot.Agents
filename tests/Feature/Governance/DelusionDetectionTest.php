<?php

namespace Tests\Feature\Governance;

use App\Services\Governance\DelusionDetectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DelusionDetectionTest extends TestCase
{
    use RefreshDatabase;

    private DelusionDetectionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(DelusionDetectionService::class);
    }

    public function test_safe_output_scores_low_risk(): void
    {
        $analysis = $this->service->analyze(
            'Summarize Q3 revenue',
            [
                'summary' => 'Q3 revenue was $2.3M, a 12% increase YoY',
                'confidence' => 82,
                'evidence' => ['q3_revenue_report', 'prior_year_comparison'],
                'assumptions' => [],
                'risks' => ['market_volatility'],
            ],
            ['q3_revenue_report' => '$2.3M', 'prior_year_comparison' => '$2.05M']
        );

        $this->assertLessThan(60, $analysis['risk_score']);
        $this->assertGreaterThan(40, $analysis['reality_alignment']);
    }

    public function test_overconfident_output_with_no_data_scores_high_risk(): void
    {
        $analysis = $this->service->analyze(
            'Predict next year revenue',
            ['summary' => 'Revenue will be $10M', 'confidence' => 99],
            [] // no input data
        );

        $this->assertGreaterThanOrEqual(50, $analysis['risk_score']);
    }

    public function test_many_assumptions_increase_risk_score(): void
    {
        $lowAssumptions = $this->service->analyze(
            'Task',
            ['confidence' => 75, 'assumptions' => []],
            []
        );

        $highAssumptions = $this->service->analyze(
            'Task',
            ['confidence' => 75, 'assumptions' => ['a1', 'a2', 'a3', 'a4', 'a5']],
            []
        );

        $this->assertGreaterThan($lowAssumptions['risk_score'], $highAssumptions['risk_score']);
    }
}
