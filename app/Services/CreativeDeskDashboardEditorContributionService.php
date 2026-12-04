<?php

namespace App\Services;

use App\Http\Requests\CreativeDesk\CreativeDeskDashboardEditorContributionRequest;
use App\Repositories\CreativeDeskDashboardRepository;
use App\Support\CreativeDeskDashboardFilter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class CreativeDeskDashboardEditorContributionService
{
    public function __construct(private CreativeDeskDashboardRepository $repository) {}

    /**
     * Aggregate separate Editor assignment and editing completion metrics using verified historical events
     * and completion timestamps, without mutating data or reconstructing missing history by assumption.
     *
     * @return array<string, mixed>
     */
    public function summary(
        CreativeDeskDashboardFilter $filter,
        int $page = 1,
        int $perPage = CreativeDeskDashboardEditorContributionRequest::DEFAULT_PER_PAGE,
    ): array {
        $hasAccountScopeFilter = $filter->editorIds !== [] || $filter->divisionIds !== [];

        // 1. Verified assignment events in period (non-archived contents matching apps/types/statuses).
        $assignmentEvents = $this->repository->editorAssignmentEventsInPeriod($filter);
        $validFormatAssignmentEvents = [];
        $malformedAssignmentEventCount = 0;
        $candidateAccountIds = [];

        foreach ($assignmentEvents as $event) {
            $parsedAccountId = $this->parsePositiveAccountId($event->to_value);

            if ($parsedAccountId === null) {
                $malformedAssignmentEventCount++;

                continue;
            }

            $validFormatAssignmentEvents[] = [
                'content_id' => (int) $event->content_id,
                'account_id' => $parsedAccountId,
            ];
            $candidateAccountIds[$parsedAccountId] = true;
        }

        // 2. Unique completed contents in period (non-archived contents with creative_done_at in period).
        $completedContents = $this->repository->completedContentsInPeriod($filter);
        $completedContentIds = $completedContents
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $eventsByContent = $this->repository
            ->editorAssignmentEventsForContents($completedContentIds)
            ->groupBy(fn (object $event) => (int) $event->content_id);

        $resolvedCompletions = [];
        foreach ($completedContents as $content) {
            $contentId = (int) $content->id;
            $resolvedAccountId = $this->resolveHistoricalEditorAtCompletion(
                (string) $content->creative_done_at,
                $eventsByContent->get($contentId),
            );

            if ($resolvedAccountId !== null) {
                $candidateAccountIds[$resolvedAccountId] = true;
            }

            if ($content->editor_account_id !== null) {
                $candidateAccountIds[(int) $content->editor_account_id] = true;
            }

            $resolvedCompletions[] = [
                'content_id' => $contentId,
                'current_editor_account_id' => $content->editor_account_id !== null ? (int) $content->editor_account_id : null,
                'resolved_account_id' => $resolvedAccountId,
            ];
        }

        // 3. Batch-load all referenced accounts (retaining inactive accounts and nullable divisions).
        $accountsById = $this->repository
            ->accountsByIds(array_keys($candidateAccountIds))
            ->keyBy(fn (object $account) => (int) $account->id);

        // 4. Count unique assigned contents per Editor using historical event editor.
        $assignedContentSetsByAccount = [];
        $uniqueAssignedContentIds = [];
        $invalidAssignmentEventCount = $malformedAssignmentEventCount;

        foreach ($validFormatAssignmentEvents as $event) {
            $accountId = $event['account_id'];
            $account = $accountsById->get($accountId);

            if ($account === null) {
                $invalidAssignmentEventCount++;

                continue;
            }

            if (! $this->accountMatchesFilter($account, $filter)) {
                continue;
            }

            $assignedContentSetsByAccount[$accountId][$event['content_id']] = true;
            $uniqueAssignedContentIds[$event['content_id']] = true;
        }

        if ($hasAccountScopeFilter) {
            $invalidAssignmentEventCount = 0;
        }

        // 5. Count unique completed contents per Editor using historical editor at creative_done_at.
        $completedCountsByAccount = [];
        $completedWithoutEditorHistoryCount = 0;

        foreach ($resolvedCompletions as $completion) {
            $resolvedAccountId = $completion['resolved_account_id'];
            $resolvedAccount = $resolvedAccountId !== null ? $accountsById->get($resolvedAccountId) : null;

            if ($resolvedAccount !== null) {
                if ($this->accountMatchesFilter($resolvedAccount, $filter)) {
                    $completedCountsByAccount[$resolvedAccountId] = ($completedCountsByAccount[$resolvedAccountId] ?? 0) + 1;
                }

                continue;
            }

            if (! $hasAccountScopeFilter) {
                $completedWithoutEditorHistoryCount++;

                continue;
            }

            $currentEditorId = $completion['current_editor_account_id'];
            $currentAccount = $currentEditorId !== null ? $accountsById->get($currentEditorId) : null;

            if ($currentAccount !== null && $this->accountMatchesFilter($currentAccount, $filter)) {
                $completedWithoutEditorHistoryCount++;
            }
        }

        // 6. Build deterministic editor rows (fullname ASC, id ASC) and division rollups.
        $matchedLookup = array_fill_keys(
            array_merge(array_keys($assignedContentSetsByAccount), array_keys($completedCountsByAccount)),
            true,
        );

        $allItems = [];
        $divisionBuckets = [];
        $assignedTotal = 0;
        $completedTotal = 0;

        foreach ($accountsById as $accountId => $account) {
            if (! isset($matchedLookup[$accountId])) {
                continue;
            }

            $assignedCount = count($assignedContentSetsByAccount[$accountId] ?? []);
            $completedCount = $completedCountsByAccount[$accountId] ?? 0;

            $assignedTotal += $assignedCount;
            $completedTotal += $completedCount;

            $hasDivision = $account->division_id !== null;
            $division = $hasDivision ? [
                'id' => (int) $account->division_id,
                'code_division' => (string) $account->division_code,
                'name' => (string) $account->division_name,
            ] : null;
            $divisionLabel = $hasDivision ? (string) $account->division_name : 'Tanpa divisi';
            $isEligibleDivision = $hasDivision && CreativeDeskDashboardFilter::isEligibleEditorDivision(
                (string) $account->division_code,
                (string) $account->division_name,
            );

            $allItems[] = [
                'account_id' => $accountId,
                'fullname' => (string) $account->fullname,
                'username' => (string) $account->username,
                'is_active' => (bool) $account->is_active,
                'account_status' => (bool) $account->is_active ? 'active' : 'inactive',
                'division_id' => $hasDivision ? (int) $account->division_id : null,
                'division' => $division,
                'division_label' => $divisionLabel,
                'division_status' => $hasDivision ? 'assigned' : 'unassigned',
                'is_eligible_division' => $isEligibleDivision,
                'assigned_count' => $assignedCount,
                'completed_count' => $completedCount,
                'drilldown' => [
                    'editor_id' => $accountId,
                    'assigned' => [
                        'editor_ids' => [$accountId],
                        'editor_metric' => 'assigned',
                        'date_basis' => 'events.at',
                        'date_from' => $filter->dateFrom(),
                        'date_to' => $filter->dateTo(),
                    ],
                    'completed' => [
                        'editor_ids' => [$accountId],
                        'editor_metric' => 'completed',
                        'date_basis' => 'contents.creative_done_at',
                        'date_from' => $filter->dateFrom(),
                        'date_to' => $filter->dateTo(),
                    ],
                ],
            ];

            $divisionKey = $hasDivision ? 'div:'.((int) $account->division_id) : 'unassigned';
            if (! isset($divisionBuckets[$divisionKey])) {
                $divisionBuckets[$divisionKey] = [
                    'division_id' => $hasDivision ? (int) $account->division_id : null,
                    'code_division' => $hasDivision ? (string) $account->division_code : null,
                    'name' => $hasDivision ? (string) $account->division_name : null,
                    'label' => $divisionLabel,
                    'is_eligible_division' => $isEligibleDivision,
                    'editor_count' => 0,
                    'assigned_count' => 0,
                    'completed_count' => 0,
                ];
            }

            $divisionBuckets[$divisionKey]['editor_count']++;
            $divisionBuckets[$divisionKey]['assigned_count'] += $assignedCount;
            $divisionBuckets[$divisionKey]['completed_count'] += $completedCount;
        }

        $divisions = array_values($divisionBuckets);
        usort($divisions, function (array $a, array $b): int {
            if ($a['division_id'] === null && $b['division_id'] === null) {
                return 0;
            }
            if ($a['division_id'] === null) {
                return 1;
            }
            if ($b['division_id'] === null) {
                return -1;
            }

            $nameCompare = strcasecmp((string) $a['name'], (string) $b['name']);

            return $nameCompare !== 0 ? $nameCompare : ($a['division_id'] <=> $b['division_id']);
        });

        // 7. Paginate editor rows while preserving full-filter summary and division rollups.
        $totalEditors = count($allItems);
        $lastPage = max(1, (int) ceil($totalEditors / $perPage));
        $offset = ($page - 1) * $perPage;
        $pagedItems = array_slice($allItems, $offset, $perPage);
        $from = $pagedItems === [] ? null : $offset + 1;
        $to = $pagedItems === [] ? null : $offset + count($pagedItems);

        // 8. Surface explicit data limitations without fabricating missing history.
        $contentsWithoutAssignmentHistoryCount = $this->repository->countContentsWithoutAssignmentHistory($filter);
        $completedWithoutTimestampCount = $this->repository->countCompletedContentsWithoutTimestamp($filter);
        $dataLimitations = $this->buildDataLimitations(
            $contentsWithoutAssignmentHistoryCount,
            $completedWithoutEditorHistoryCount,
            $completedWithoutTimestampCount,
            $invalidAssignmentEventCount,
        );

        return [
            'filter' => $filter->toArray(),
            'is_empty' => $totalEditors === 0,
            'metric_definitions' => [
                'assigned' => [
                    'label' => 'Jumlah Penugasan',
                    'source' => 'events',
                    'field' => CreativeDeskDashboardFilter::EVENT_FIELD_EDITOR,
                    'date_basis' => 'events.at',
                    'uniqueness' => 'unique_content_per_editor_in_period',
                    'attribution' => 'historical_event_to_value',
                ],
                'completed' => [
                    'label' => 'Jumlah Editing Selesai',
                    'source' => 'contents',
                    'field' => 'creative_done_at',
                    'date_basis' => 'contents.creative_done_at',
                    'uniqueness' => 'unique_content',
                    'attribution' => 'historical_editor_at_completion',
                ],
            ],
            'summary' => [
                'total_editors' => $totalEditors,
                'assigned_total' => $assignedTotal,
                'unique_assigned_contents_count' => count($uniqueAssignedContentIds),
                'completed_total' => $completedTotal,
            ],
            'divisions' => $divisions,
            'items' => $pagedItems,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $totalEditors,
                'last_page' => $lastPage,
                'from' => $from,
                'to' => $to,
            ],
            'data_limitations' => $dataLimitations,
        ];
    }

    /**
     * Resolve the historical editor assigned to a content at its creative_done_at timestamp.
     * Uses the latest assignment event at/before completion (to_value), or if only post-completion
     * events exist, the earliest post-completion event's previous editor (from_value).
     * Returns null when no verifiable editor history exists.
     *
     * @param  Collection<int, object>|null  $contentEvents
     */
    private function resolveHistoricalEditorAtCompletion(string $creativeDoneAt, ?Collection $contentEvents): ?int
    {
        if ($contentEvents === null || $contentEvents->isEmpty()) {
            return null;
        }

        $doneAt = CarbonImmutable::parse($creativeDoneAt, CreativeDeskDashboardFilter::TIMEZONE);
        $lastAtOrBefore = null;
        $firstAfter = null;

        foreach ($contentEvents as $event) {
            $eventAt = CarbonImmutable::parse((string) $event->at, CreativeDeskDashboardFilter::TIMEZONE);

            if ($eventAt->lte($doneAt)) {
                $lastAtOrBefore = $event;

                continue;
            }

            if ($firstAfter === null) {
                $firstAfter = $event;
                break;
            }
        }

        if ($lastAtOrBefore !== null) {
            return $this->parsePositiveAccountId($lastAtOrBefore->to_value);
        }

        if ($firstAfter !== null) {
            return $this->parsePositiveAccountId($firstAfter->from_value);
        }

        return null;
    }

    private function parsePositiveAccountId(mixed $raw): ?int
    {
        if (! is_string($raw) && ! is_int($raw)) {
            return null;
        }

        $trimmed = trim((string) $raw);
        if (preg_match('/^[1-9]\d*$/', $trimmed) !== 1) {
            return null;
        }

        return (int) $trimmed;
    }

    private function accountMatchesFilter(object $account, CreativeDeskDashboardFilter $filter): bool
    {
        if ($filter->editorIds !== [] && ! in_array((int) $account->id, $filter->editorIds, true)) {
            return false;
        }

        if ($filter->divisionIds !== []) {
            if ($account->division_id === null) {
                return false;
            }

            if (! in_array((int) $account->division_id, $filter->divisionIds, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{
     *     has_limitations: bool,
     *     contents_without_assignment_history_count: int,
     *     completed_without_editor_history_count: int,
     *     completed_without_timestamp_count: int,
     *     invalid_assignment_event_count: int,
     *     notes: list<string>,
     * }
     */
    private function buildDataLimitations(
        int $contentsWithoutAssignmentHistoryCount,
        int $completedWithoutEditorHistoryCount,
        int $completedWithoutTimestampCount,
        int $invalidAssignmentEventCount,
    ): array {
        $notes = [];

        if ($contentsWithoutAssignmentHistoryCount > 0) {
            $notes[] = "{$contentsWithoutAssignmentHistoryCount} konten memiliki Editor aktif tanpa histori assignment di tabel events sehingga tidak dihitung pada Jumlah Penugasan.";
        }

        if ($completedWithoutEditorHistoryCount > 0) {
            $notes[] = "{$completedWithoutEditorHistoryCount} konten selesai editing pada periode ini tidak memiliki histori Editor yang valid saat penyelesaian sehingga tidak diatribusikan ke Jumlah Editing Selesai.";
        }

        if ($completedWithoutTimestampCount > 0) {
            $notes[] = "{$completedWithoutTimestampCount} konten berstatus selesai editing tidak memiliki timestamp creative_done_at sehingga tidak dihitung pada Jumlah Editing Selesai.";
        }

        if ($invalidAssignmentEventCount > 0) {
            $notes[] = "{$invalidAssignmentEventCount} event assignment Editor pada periode ini memiliki referensi akun tidak valid atau tidak ditemukan di tabel accounts sehingga diabaikan.";
        }

        return [
            'has_limitations' => $notes !== [],
            'contents_without_assignment_history_count' => $contentsWithoutAssignmentHistoryCount,
            'completed_without_editor_history_count' => $completedWithoutEditorHistoryCount,
            'completed_without_timestamp_count' => $completedWithoutTimestampCount,
            'invalid_assignment_event_count' => $invalidAssignmentEventCount,
            'notes' => $notes,
        ];
    }
}
