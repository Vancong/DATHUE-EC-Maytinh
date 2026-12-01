<?php

namespace App\Services\AI;

class InventoryRecommendationService
{
    public function __construct(
        protected AIServiceClient $aiClient
    ) {}

    /**
     * Retrieve current inventory planning policy assumptions (default + admin overrides).
     *
     * @return array{lead_time_days: int, safety_stock_days: int, service_level_z: float, overstock_days_threshold: int, is_assumption: bool}
     */
    public function getPolicy(): array
    {
        $defaults = config('ai.inventory_policy', [
            'lead_time_days' => 5,
            'safety_stock_days' => 2,
            'service_level_z' => 1.65,
            'overstock_days_threshold' => 75,
            'is_assumption' => true,
        ]);

        $storagePath = (string) config('ai.policy_storage_path');
        if ($storagePath !== '' && is_file($storagePath)) {
            $raw = file_get_contents($storagePath);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                return [
                    'lead_time_days' => max(1, (int) ($decoded['lead_time_days'] ?? $defaults['lead_time_days'])),
                    'safety_stock_days' => max(0, (int) ($decoded['safety_stock_days'] ?? $defaults['safety_stock_days'])),
                    'service_level_z' => max(0.5, (float) ($decoded['service_level_z'] ?? $defaults['service_level_z'])),
                    'overstock_days_threshold' => max(15, (int) ($decoded['overstock_days_threshold'] ?? $defaults['overstock_days_threshold'])),
                    'is_assumption' => true,
                ];
            }
        }

        return [
            'lead_time_days' => (int) $defaults['lead_time_days'],
            'safety_stock_days' => (int) $defaults['safety_stock_days'],
            'service_level_z' => (float) $defaults['service_level_z'],
            'overstock_days_threshold' => (int) $defaults['overstock_days_threshold'],
            'is_assumption' => true,
        ];
    }

    /**
     * Save updated planning assumptions without modifying any stock_quantity or supplier data.
     *
     * @param  array{lead_time_days: int, safety_stock_days: int, service_level_z?: float, overstock_days_threshold?: int}  $newPolicy
     * @return array{lead_time_days: int, safety_stock_days: int, service_level_z: float, overstock_days_threshold: int, is_assumption: bool}
     */
    public function updatePolicy(array $newPolicy): array
    {
        $current = $this->getPolicy();
        $merged = [
            'lead_time_days' => max(1, min(60, (int) ($newPolicy['lead_time_days'] ?? $current['lead_time_days']))),
            'safety_stock_days' => max(0, min(30, (int) ($newPolicy['safety_stock_days'] ?? $current['safety_stock_days']))),
            'service_level_z' => max(0.5, min(3.5, (float) ($newPolicy['service_level_z'] ?? $current['service_level_z']))),
            'overstock_days_threshold' => max(15, min(365, (int) ($newPolicy['overstock_days_threshold'] ?? $current['overstock_days_threshold']))),
            'is_assumption' => true,
            'updated_at' => now()->toIso8601String(),
        ];

        $storagePath = (string) config('ai.policy_storage_path');
        if ($storagePath !== '') {
            $dir = dirname($storagePath);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($storagePath, json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        return $merged;
    }

    /**
     * Fetch AI-driven inventory recommendations for all active products.
     * Advisory only — never alters `products.stock_quantity` or creates stock imports automatically.
     *
     * @return array<string, mixed>
     */
    public function getRecommendations(int $horizonDays = 7): array
    {
        $horizonDays = in_array($horizonDays, [7, 30], true) ? $horizonDays : 7;
        $policy = $this->getPolicy();

        return $this->aiClient->getInventoryRecommendations($horizonDays, [
            'lead_time_days' => $policy['lead_time_days'],
            'safety_stock_days' => $policy['safety_stock_days'],
            'service_level_z' => $policy['service_level_z'],
            'overstock_days_threshold' => $policy['overstock_days_threshold'],
        ]);
    }
}
