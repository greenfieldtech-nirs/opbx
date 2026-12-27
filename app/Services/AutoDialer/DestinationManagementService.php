<?php

declare(strict_types=1);

namespace App\Services\AutoDialer;

use App\Enums\DestinationStatus;
use App\Models\AutoDialerCampaign;
use App\Models\AutoDialerDestination;
use App\Models\AutoDialerList;
use App\Scopes\OrganizationScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Destination Management Service
 *
 * Handles destination queries and updates for the dialer worker.
 * All methods bypass organization scope for worker API access.
 */
class DestinationManagementService
{
    /**
     * Get list IDs for a campaign.
     *
     * @return array<int>
     */
    public function getListIdsForCampaign(int $campaignId): array
    {
        return OrganizationScope::bypass(
            fn () => AutoDialerList::where('campaign_id', $campaignId)
                ->pluck('id')
                ->toArray()
        );
    }

    /**
     * Get pending destinations for a campaign.
     *
     * @return Collection<int, AutoDialerDestination>
     */
    public function getPendingDestinations(int $campaignId, int $limit = 50): Collection
    {
        $listIds = $this->getListIdsForCampaign($campaignId);

        if (empty($listIds)) {
            return collect();
        }

        $campaign = OrganizationScope::bypass(
            fn () => AutoDialerCampaign::find($campaignId)
        );

        if (! $campaign) {
            return collect();
        }

        return OrganizationScope::bypass(function () use ($listIds, $campaign, $limit) {
            return AutoDialerDestination::whereIn('list_id', $listIds)
                ->where('status', DestinationStatus::PENDING)
                ->where('dial_attempts', '<', $campaign->max_dial_attempts)
                ->where(function ($query) {
                    $query->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now());
                })
                ->orderBy('created_at', 'asc')
                ->limit($limit)
                ->get();
        });
    }

    /**
     * Get retry destinations for a campaign.
     *
     * Returns destinations with retryable dispositions
     * where next retry time has been reached.
     *
     * @return Collection<int, AutoDialerDestination>
     */
    public function getRetryDestinations(int $campaignId, int $limit = 50): Collection
    {
        $listIds = $this->getListIdsForCampaign($campaignId);

        if (empty($listIds)) {
            return collect();
        }

        $campaign = OrganizationScope::bypass(
            fn () => AutoDialerCampaign::find($campaignId)
        );

        if (! $campaign) {
            return collect();
        }

        $retryableDispositions = ['busy', 'no-answer', 'cancelled'];

        return OrganizationScope::bypass(function () use ($listIds, $campaign, $limit, $retryableDispositions) {
            return AutoDialerDestination::whereIn('list_id', $listIds)
                ->whereIn('last_disposition', $retryableDispositions)
                ->where('dial_attempts', '<', $campaign->max_dial_attempts)
                ->where(function ($query) {
                    $query->whereNull('next_retry_at')
                        ->orWhere('next_retry_at', '<=', now());
                })
                ->orderBy('next_retry_at', 'asc')
                ->limit($limit)
                ->get();
        });
    }

    /**
     * Find a destination by ID.
     */
    public function findById(int $destinationId): ?AutoDialerDestination
    {
        return OrganizationScope::bypass(
            fn () => AutoDialerDestination::find($destinationId)
        );
    }

    /**
     * Whether the destination sits in a list of this campaign and in the campaign's organization.
     */
    public function belongsToCampaign(AutoDialerDestination $destination, AutoDialerCampaign $campaign): bool
    {
        return $destination->organization_id === $campaign->organization_id
            && OrganizationScope::bypass(
                fn () => AutoDialerList::whereKey($destination->list_id)->where('campaign_id', $campaign->id)->exists()
            );
    }

    /**
     * Atomically claim a pending destination for dialling.
     *
     * Returns false when another request already claimed it (or it is no longer
     * pending), so a destination can never be dialled twice.
     */
    public function claimForDialing(int $destinationId): bool
    {
        return OrganizationScope::bypass(
            fn () => AutoDialerDestination::whereKey($destinationId)
                ->where('status', DestinationStatus::PENDING)
                ->update([
                    'status' => DestinationStatus::DIALING,
                    'dial_attempts' => DB::raw('dial_attempts + 1'),
                    'last_dialed_at' => now(),
                ]) === 1
        );
    }

    /** Consecutive initiate errors after which a destination is failed instead of retried. */
    public const MAX_INITIATE_FAILURES = 3;

    /**
     * Undo a claim after a definite failure to place the call (the attempt stays counted).
     *
     * Schedules the next try with backoff (next_retry_at), or fails the destination after
     * MAX_INITIATE_FAILURES consecutive errors. Returns true when it was failed.
     */
    public function releaseClaim(int $destinationId, string $error): bool
    {
        return OrganizationScope::bypass(function () use ($destinationId, $error) {
            $destination = AutoDialerDestination::find($destinationId);
            if (! $destination || $destination->status !== DestinationStatus::DIALING) {
                return false;
            }

            $failures = $destination->consecutive_initiate_failures + 1;
            $failed = $failures >= self::MAX_INITIATE_FAILURES;

            $destination->update([
                'status' => $failed ? DestinationStatus::FAILED : DestinationStatus::PENDING,
                'consecutive_initiate_failures' => $failures,
                'next_retry_at' => $failed ? null : now()->addMinutes(2 ** ($failures - 1)),
                'last_error' => mb_substr($error, 0, 250),
            ]);

            return $failed;
        });
    }

    public function clearInitiateFailures(int $destinationId): void
    {
        OrganizationScope::bypass(
            fn () => AutoDialerDestination::whereKey($destinationId)
                ->where('consecutive_initiate_failures', '>', 0)
                ->update(['consecutive_initiate_failures' => 0])
        );
    }

    /**
     * Update destination with disposition result.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateDisposition(AutoDialerDestination $destination, array $data): void
    {
        OrganizationScope::bypass(function () use ($destination, $data) {
            $destination->update([
                'last_disposition' => $data['disposition'] ?? null,
                'duration' => $data['duration'] ?? 0,
                'billsec' => $data['billsec'] ?? 0,
                'status' => $data['status'],
                'next_retry_at' => $data['next_retry_at'] ?? null,
            ]);
        });
    }

    /**
     * Mark destination as completed.
     */
    public function markAsCompleted(AutoDialerDestination $destination, ?string $disposition = null, ?int $duration = null, ?int $billsec = null): void
    {
        OrganizationScope::bypass(function () use ($destination, $disposition, $duration, $billsec) {
            $destination->update([
                'status' => DestinationStatus::COMPLETED,
                'last_disposition' => $disposition ?? 'completed',
                'duration' => $duration ?? 0,
                'billsec' => $billsec ?? 0,
            ]);
        });
    }

    /**
     * Mark destination as failed.
     */
    public function markAsFailed(AutoDialerDestination $destination, ?string $disposition = null, ?int $duration = null, ?int $billsec = null): void
    {
        OrganizationScope::bypass(function () use ($destination, $disposition, $duration, $billsec) {
            $destination->update([
                'status' => DestinationStatus::FAILED,
                'last_disposition' => $disposition ?? 'failed',
                'duration' => $duration ?? 0,
                'billsec' => $billsec ?? 0,
            ]);
        });
    }

    /**
     * Mark destination as pending for retry.
     */
    public function scheduleRetry(AutoDialerDestination $destination, string $nextRetryAt, ?string $disposition = null): void
    {
        OrganizationScope::bypass(function () use ($destination, $nextRetryAt, $disposition) {
            $destination->update([
                'status' => DestinationStatus::PENDING,
                'next_retry_at' => $nextRetryAt,
                'last_disposition' => $disposition ?? $destination->last_disposition,
            ]);
        });
    }

    /**
     * Count pending destinations for a campaign.
     */
    public function countPending(int $campaignId): int
    {
        $listIds = $this->getListIdsForCampaign($campaignId);

        if (empty($listIds)) {
            return 0;
        }

        return OrganizationScope::bypass(
            fn () => AutoDialerDestination::whereIn('list_id', $listIds)
                ->where('status', DestinationStatus::PENDING)
                ->count()
        );
    }

    /**
     * Count destinations ready for retry.
     */
    public function countRetryReady(int $campaignId): int
    {
        $listIds = $this->getListIdsForCampaign($campaignId);

        if (empty($listIds)) {
            return 0;
        }

        $retryableDispositions = ['busy', 'no-answer', 'cancelled'];

        return OrganizationScope::bypass(
            fn () => AutoDialerDestination::whereIn('list_id', $listIds)
                ->whereIn('last_disposition', $retryableDispositions)
                ->where(function ($query) {
                    $query->whereNull('next_retry_at')
                        ->orWhere('next_retry_at', '<=', now());
                })
                ->count()
        );
    }

    /**
     * Count total destinations for a campaign.
     */
    public function countTotal(int $campaignId): int
    {
        $listIds = $this->getListIdsForCampaign($campaignId);

        if (empty($listIds)) {
            return 0;
        }

        return OrganizationScope::bypass(
            fn () => AutoDialerDestination::whereIn('list_id', $listIds)->count()
        );
    }

    /**
     * Get retry queue depth across all campaigns.
     *
     * Used for health checks.
     */
    public function countGlobalRetryQueue(): int
    {
        $retryableDispositions = ['busy', 'no-answer', 'cancelled'];

        return OrganizationScope::bypass(
            fn () => AutoDialerDestination::whereIn('last_disposition', $retryableDispositions)
                ->where(function ($query) {
                    $query->whereNull('next_retry_at')
                        ->orWhere('next_retry_at', '<=', now());
                })
                ->count()
        );
    }

    /**
     * Check if destination has reached max dial attempts.
     */
    public function hasReachedMaxAttempts(AutoDialerDestination $destination, int $maxAttempts): bool
    {
        return $destination->dial_attempts >= $maxAttempts;
    }

    /**
     * Reset dial attempts for a destination and set status to pending.
     */
    public function resetDialAttempts(AutoDialerDestination $destination): void
    {
        OrganizationScope::bypass(function () use ($destination) {
            $destination->update([
                'dial_attempts' => 0,
                'status' => DestinationStatus::PENDING,
                'last_disposition' => null,
                'next_retry_at' => null,
                'last_dialed_at' => null,
            ]);
        });
    }

    /**
     * Bulk reset dial attempts for multiple destinations.
     *
     * @param  array<int>  $destinationIds
     */
    public function bulkResetDialAttempts(array $destinationIds): int
    {
        return OrganizationScope::bypass(function () use ($destinationIds) {
            return AutoDialerDestination::whereIn('id', $destinationIds)
                ->update([
                    'dial_attempts' => 0,
                    'status' => DestinationStatus::PENDING,
                    'last_disposition' => null,
                    'next_retry_at' => null,
                    'last_dialed_at' => null,
                ]);
        });
    }

    /**
     * Reset all pending destinations in a list.
     */
    public function resetPendingDestinations(int $listId): int
    {
        return OrganizationScope::bypass(function () use ($listId) {
            return AutoDialerDestination::where('list_id', $listId)
                ->where('status', DestinationStatus::PENDING)
                ->update([
                    'dial_attempts' => 0,
                    'status' => DestinationStatus::PENDING,
                    'last_disposition' => null,
                    'next_retry_at' => null,
                    'last_dialed_at' => null,
                ]);
        });
    }

    /**
     * Check if destination is ready for retry.
     */
    public function isReadyForRetry(AutoDialerDestination $destination): bool
    {
        if ($destination->next_retry_at === null) {
            return true;
        }

        return now()->gte($destination->next_retry_at);
    }
}
