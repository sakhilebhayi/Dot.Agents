<?php

namespace App\Services\Governance;

use App\Models\AgentDeployment;
use App\Services\Governance\Immune\DeploymentAnomalyDetectors;

/**
 * Digital Immune System
 *
 * Autonomous defense layer that monitors agent behavior,
 * detects threats, and auto-remediates where possible.
 */
class DigitalImmuneSystem
{
    private readonly DeploymentAnomalyDetectors $detectors;

    public function __construct(
        private readonly AuditService $auditService
    ) {
        $this->detectors = new DeploymentAnomalyDetectors($auditService);
    }

    /**
     * Run a full health check on all active deployments in an organization.
     */
    public function runHealthCheck(int $organizationId): array
    {
        $deployments = AgentDeployment::where('organization_id', $organizationId)
            ->where('status', 'active')
            ->with(['agent', 'latestScorecard'])
            ->get();

        $report = [
            'checked_at' => now()->toIso8601String(),
            'total_agents' => $deployments->count(),
            'healthy' => 0,
            'warnings' => 0,
            'critical' => 0,
            'quarantined' => 0,
            'events' => [],
        ];

        foreach ($deployments as $deployment) {
            $status = $this->checkDeployment($deployment);
            $report[$status['health']]++;
            if (! empty($status['events'])) {
                $report['events'] = array_merge($report['events'], $status['events']);
            }
        }

        return $report;
    }

    /**
     * Check an individual deployment for anomalies.
     */
    public function checkDeployment(AgentDeployment $deployment): array
    {
        $events = [];
        $health = 'healthy';

        // 1. Check for agent drift (performance degradation)
        $driftResult = $this->detectors->detectAgentDrift($deployment);
        if ($driftResult['detected']) {
            $events[] = $driftResult;
            $health = 'warnings';
        }

        // 2. Check for high delusion rate
        $delusionResult = $this->detectors->checkDelusionRate($deployment);
        if ($delusionResult['detected']) {
            $events[] = $delusionResult;
            $health = 'critical';
            $this->handleHighDelusionRate($deployment);
        }

        // 3. Check for unusual task failure rate
        $failureResult = $this->detectors->checkFailureRate($deployment);
        if ($failureResult['detected']) {
            $events[] = $failureResult;
            $health = $health === 'healthy' ? 'warnings' : $health;
        }

        // 4. Check for excessive token usage (cost anomaly)
        $usageResult = $this->detectors->checkUsageAnomaly($deployment);
        if ($usageResult['detected']) {
            $events[] = $usageResult;
            if ($usageResult['severity'] === 'critical') {
                $health = 'quarantined';
                $this->quarantineDeployment($deployment, $usageResult['reason']);
            } else {
                $health = $health === 'healthy' ? 'warnings' : $health;
            }
        }

        // 5. Check for unapproved autonomous actions
        $autonomyResult = $this->detectors->checkAutonomyViolations($deployment);
        if ($autonomyResult['detected']) {
            $events[] = $autonomyResult;
            $health = 'quarantined';
            $this->quarantineDeployment($deployment, $autonomyResult['reason']);
        }

        return ['health' => $health, 'events' => $events, 'deployment_id' => $deployment->id];
    }

    private function handleHighDelusionRate(AgentDeployment $deployment): void
    {
        // Increase the confidence threshold required for approval
        $deployment->update([
            'confidence_threshold' => min(95, $deployment->confidence_threshold + 15),
            'requires_human_approval' => true,
        ]);

        $this->auditService->logSecurityEvent(
            $deployment->organization_id,
            'auto_remediation',
            'warning',
            'Auto-remediation: Approval threshold increased',
            "DIS increased approval threshold for {$deployment->display_name} due to high delusion rate",
            ['new_threshold' => $deployment->confidence_threshold],
            $deployment->id
        );
    }

    public function quarantineDeployment(AgentDeployment $deployment, string $reason): void
    {
        $deployment->update(['status' => 'suspended']);

        $this->auditService->logSecurityEvent(
            $deployment->organization_id,
            'agent_quarantined',
            'critical',
            "Agent Quarantined: {$deployment->display_name}",
            "Digital Immune System quarantined agent: {$reason}",
            ['reason' => $reason],
            $deployment->id
        );
    }
}
