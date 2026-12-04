<?php

namespace Tests\Feature\CreativeDesk;

use App\Models\Account;
use App\Models\Content;
use App\Models\Division;
use App\Models\Role;
use App\Support\CreativeDeskDashboardFilter;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CreativeDeskDashboardEditorContributionTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/creative-desk/dashboard/editor-contributions';

    private Account $admin;

    private Division $marketing;

    private Division $creative;

    private Division $operations;

    private Account $mktEditor;

    private Account $crtEditor;

    private Account $crtInactive;

    private Account $opsAccount;

    private Account $noDivisionAccount;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Jakarta']);
        $this->travelTo(CarbonImmutable::create(2026, 12, 15, 10, 0, 0, 'Asia/Jakarta'));

        $this->seed(DatabaseSeeder::class);

        $this->admin = Account::where('username', 'admin')->firstOrFail();

        $this->marketing = Division::create(['code_division' => 'MKT', 'name' => 'Marketing']);
        $this->creative = Division::create(['code_division' => 'CRT', 'name' => 'Creative']);
        $this->operations = Division::create(['code_division' => 'OPS', 'name' => 'Operations']);

        $employeeRoleId = Role::where('code_role', Role::EMPLOYEE)->value('id');

        $this->mktEditor = Account::create([
            'role_id' => $employeeRoleId,
            'division_id' => $this->marketing->id,
            'fullname' => 'Ayu Marketing',
            'username' => 'ayu.mkt',
            'password' => 'Secret123!',
            'is_active' => true,
        ]);

        $this->crtEditor = Account::create([
            'role_id' => $employeeRoleId,
            'division_id' => $this->creative->id,
            'fullname' => 'Dimas Creative',
            'username' => 'dimas.crt',
            'password' => 'Secret123!',
            'is_active' => true,
        ]);

        $this->crtInactive = Account::create([
            'role_id' => $employeeRoleId,
            'division_id' => $this->creative->id,
            'fullname' => 'Sinta Eks Creative',
            'username' => 'sinta.off',
            'password' => 'Secret123!',
            'is_active' => false,
        ]);

        $this->opsAccount = Account::create([
            'role_id' => $employeeRoleId,
            'division_id' => $this->operations->id,
            'fullname' => 'Rudi Ops',
            'username' => 'rudi.ops',
            'password' => 'Secret123!',
            'is_active' => true,
        ]);

        $this->noDivisionAccount = Account::create([
            'role_id' => $employeeRoleId,
            'division_id' => null,
            'fullname' => 'Tono Tanpa Divisi',
            'username' => 'tono.null',
            'password' => 'Secret123!',
            'is_active' => true,
        ]);
    }

    public function test_guest_receives_401_and_authenticated_users_can_access_endpoint(): void
    {
        $this->getJson(self::ENDPOINT)
            ->assertUnauthorized()
            ->assertJson(['message' => 'Silakan login terlebih dahulu.']);

        $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonPath('data.filter.mode', CreativeDeskDashboardFilter::MODE_CURRENT_MONTH);

        $this->actingAs($this->crtEditor)
            ->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonPath('data.filter.month', '2026-12');
    }

    public function test_invalid_filter_and_pagination_parameters_return_422(): void
    {
        $this->actingAs($this->admin);

        $this->getJson(self::ENDPOINT.'?month=2026-12&date_from=2026-12-01&date_to=2026-12-10')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['filter']);

        $this->getJson(self::ENDPOINT.'?date_from=2026-12-20&date_to=2026-12-10')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_to']);

        $this->getJson(self::ENDPOINT.'?apps[]=unknown:1&types[]=Reels&statuses[]=script:1&division_ids[]=999&editor_ids[]=999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['apps.0', 'types.0', 'statuses.0', 'division_ids.0', 'editor_ids.0']);

        $this->getJson(self::ENDPOINT.'?page=0&per_page=0')
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'page' => 'Halaman minimal 1.',
                'per_page' => 'Jumlah per halaman harus antara 1 sampai 100.',
            ]);

        $this->getJson(self::ENDPOINT.'?page=abc&per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'page' => 'Halaman harus berupa angka.',
                'per_page' => 'Jumlah per halaman harus antara 1 sampai 100.',
            ]);
    }

    public function test_empty_dataset_returns_200_with_explicit_empty_structure(): void
    {
        $this->actingAs($this->crtEditor)
            ->getJson(self::ENDPOINT.'?month=2026-08')
            ->assertOk()
            ->assertJsonPath('data.filter.mode', 'month')
            ->assertJsonPath('data.filter.month', '2026-08')
            ->assertJsonPath('data.is_empty', true)
            ->assertJsonPath('data.summary', [
                'total_editors' => 0,
                'assigned_total' => 0,
                'unique_assigned_contents_count' => 0,
                'completed_total' => 0,
            ])
            ->assertJsonPath('data.divisions', [])
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.pagination', [
                'current_page' => 1,
                'per_page' => 10,
                'total' => 0,
                'last_page' => 1,
                'from' => null,
                'to' => null,
            ])
            ->assertJsonPath('data.data_limitations', [
                'has_limitations' => false,
                'contents_without_assignment_history_count' => 0,
                'completed_without_editor_history_count' => 0,
                'completed_without_timestamp_count' => 0,
                'invalid_assignment_event_count' => 0,
                'notes' => [],
            ])
            ->assertJsonPath('data.metric_definitions.assigned.label', 'Jumlah Penugasan')
            ->assertJsonPath('data.metric_definitions.completed.label', 'Jumlah Editing Selesai');
    }

    public function test_separates_assigned_and_completed_metrics_with_zero_values_and_cross_period_completion(): void
    {
        // Content 1: assigned to Dimas in November, completed in December.
        $contentOneId = $this->insertContent([
            'title' => 'Video Lintas Bulan',
            'created_date' => '2026-11-24',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->crtEditor->id,
            'creative_done_at' => '2026-12-03 14:30:00',
        ]);
        $this->insertEditorEvent($contentOneId, null, (string) $this->crtEditor->id, '2026-11-25 09:00:00');

        // Content 2: assigned to Ayu in December, still in progress (creative_done_at = null).
        $contentTwoId = $this->insertContent([
            'title' => 'Carousel Proses Edit',
            'type' => 'Carousel',
            'created_date' => '2026-12-04',
            'creative_status' => 'creative:1',
            'editor_account_id' => $this->mktEditor->id,
            'creative_done_at' => null,
        ]);
        $this->insertEditorEvent($contentTwoId, null, (string) $this->mktEditor->id, '2026-12-04 11:00:00');

        // November: Dimas has assigned=1, completed=0 (explicit zero, not empty).
        $november = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-11')
            ->assertOk()
            ->json('data');

        $this->assertFalse($november['is_empty']);
        $this->assertSame([
            'total_editors' => 1,
            'assigned_total' => 1,
            'unique_assigned_contents_count' => 1,
            'completed_total' => 0,
        ], $november['summary']);
        $this->assertCount(1, $november['items']);
        $this->assertSame($this->crtEditor->id, $november['items'][0]['account_id']);
        $this->assertSame(1, $november['items'][0]['assigned_count']);
        $this->assertSame(0, $november['items'][0]['completed_count']);

        // December: Ayu has assigned=1, completed=0; Dimas has assigned=0, completed=1.
        $december = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12')
            ->assertOk()
            ->json('data');

        $this->assertFalse($december['is_empty']);
        $this->assertSame([
            'total_editors' => 2,
            'assigned_total' => 1,
            'unique_assigned_contents_count' => 1,
            'completed_total' => 1,
        ], $december['summary']);

        $itemsById = collect($december['items'])->keyBy('account_id');
        $this->assertSame(1, $itemsById[$this->mktEditor->id]['assigned_count']);
        $this->assertSame(0, $itemsById[$this->mktEditor->id]['completed_count']);
        $this->assertSame(0, $itemsById[$this->crtEditor->id]['assigned_count']);
        $this->assertSame(1, $itemsById[$this->crtEditor->id]['completed_count']);

        $this->assertSame([
            'editor_id' => $this->crtEditor->id,
            'assigned' => [
                'editor_ids' => [$this->crtEditor->id],
                'editor_metric' => 'assigned',
                'date_basis' => 'events.at',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ],
            'completed' => [
                'editor_ids' => [$this->crtEditor->id],
                'editor_metric' => 'completed',
                'date_basis' => 'contents.creative_done_at',
                'date_from' => '2026-12-01',
                'date_to' => '2026-12-31',
            ],
        ], $itemsById[$this->crtEditor->id]['drilldown']);
    }

    public function test_reassignment_preserves_historical_attribution_for_both_metrics_and_editor_or_division_filters(): void
    {
        // Content A: assigned & completed by Dimas (CRT) in November, then reassigned to Ayu (MKT) in December.
        $contentA = $this->insertContent([
            'title' => 'Konten Reassigned Lintas Periode',
            'created_date' => '2026-11-18',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->mktEditor->id,
            'creative_done_at' => '2026-11-25 16:00:00',
        ]);
        $this->insertEditorEvent($contentA, null, (string) $this->crtEditor->id, '2026-11-20 09:00:00');
        $this->insertEditorEvent($contentA, (string) $this->crtEditor->id, (string) $this->mktEditor->id, '2026-12-03 10:00:00');

        // Content B: assigned to Dimas on Dec 2, completed by Dimas on Dec 5, reassigned to Ayu on Dec 10.
        $contentB = $this->insertContent([
            'title' => 'Konten Reassigned Dalam Periode',
            'created_date' => '2026-12-01',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->mktEditor->id,
            'creative_done_at' => '2026-12-05 17:00:00',
        ]);
        $this->insertEditorEvent($contentB, null, (string) $this->crtEditor->id, '2026-12-02 08:30:00');
        $this->insertEditorEvent($contentB, (string) $this->crtEditor->id, (string) $this->mktEditor->id, '2026-12-10 11:00:00');

        // November must keep both assignment and completion on Dimas (not moved to Ayu).
        $november = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-11')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $november['items']);
        $this->assertSame($this->crtEditor->id, $november['items'][0]['account_id']);
        $this->assertSame(1, $november['items'][0]['assigned_count']);
        $this->assertSame(1, $november['items'][0]['completed_count']);

        // Filtering November by Dimas or Creative still finds historical rows despite contents.editor_account_id = Ayu.
        $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-11&editor_ids[]='.$this->crtEditor->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.account_id', $this->crtEditor->id)
            ->assertJsonPath('data.items.0.assigned_count', 1)
            ->assertJsonPath('data.items.0.completed_count', 1);

        $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-11&division_ids[]='.$this->creative->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.account_id', $this->crtEditor->id)
            ->assertJsonPath('data.items.0.assigned_count', 1)
            ->assertJsonPath('data.items.0.completed_count', 1);

        // December: Dimas has 1 assigned + 1 completed; Ayu has 2 assigned + 0 completed.
        $december = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12')
            ->assertOk()
            ->json('data');

        $this->assertSame([
            'total_editors' => 2,
            'assigned_total' => 3,
            'unique_assigned_contents_count' => 2,
            'completed_total' => 1,
        ], $december['summary']);

        $itemsById = collect($december['items'])->keyBy('account_id');
        $this->assertSame(1, $itemsById[$this->crtEditor->id]['assigned_count']);
        $this->assertSame(1, $itemsById[$this->crtEditor->id]['completed_count']);
        $this->assertSame(2, $itemsById[$this->mktEditor->id]['assigned_count']);
        $this->assertSame(0, $itemsById[$this->mktEditor->id]['completed_count']);

        // Filtering December by Marketing only returns Ayu (2 assigned, 0 completed).
        $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12&division_ids[]='.$this->marketing->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.account_id', $this->mktEditor->id)
            ->assertJsonPath('data.items.0.assigned_count', 2)
            ->assertJsonPath('data.items.0.completed_count', 0);
    }

    public function test_repeated_assignment_on_same_content_and_other_events_do_not_double_count(): void
    {
        $contentId = $this->insertContent([
            'title' => 'Konten Penugasan Berulang',
            'created_date' => '2026-12-01',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->crtEditor->id,
            'creative_done_at' => '2026-12-08 15:00:00',
        ]);

        // Dimas -> Ayu -> Dimas within the same period.
        $this->insertEditorEvent($contentId, null, (string) $this->crtEditor->id, '2026-12-02 09:00:00');
        $this->insertEditorEvent($contentId, (string) $this->crtEditor->id, (string) $this->mktEditor->id, '2026-12-04 09:00:00');
        $this->insertEditorEvent($contentId, (string) $this->mktEditor->id, (string) $this->crtEditor->id, '2026-12-06 09:00:00');

        // Unrelated workflow events on the same content must never multiply counts.
        foreach (['link', 'upload_date', 'creative_status'] as $index => $field) {
            DB::table('events')->insert([
                'content_id' => $contentId,
                'user_id' => $this->admin->id,
                'field' => $field,
                'from_value' => null,
                'to_value' => 'val-'.$index,
                'reason' => null,
                'at' => '2026-12-07 10:00:00',
            ]);
        }

        $data = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12')
            ->assertOk()
            ->json('data');

        $this->assertSame([
            'total_editors' => 2,
            'assigned_total' => 2,
            'unique_assigned_contents_count' => 1,
            'completed_total' => 1,
        ], $data['summary']);

        $itemsById = collect($data['items'])->keyBy('account_id');
        $this->assertSame(1, $itemsById[$this->crtEditor->id]['assigned_count']);
        $this->assertSame(1, $itemsById[$this->crtEditor->id]['completed_count']);
        $this->assertSame(1, $itemsById[$this->mktEditor->id]['assigned_count']);
        $this->assertSame(0, $itemsById[$this->mktEditor->id]['completed_count']);
    }

    public function test_post_completion_reassignment_uses_from_value_and_unassigned_completion_is_not_assumed(): void
    {
        // Content 1: no prior event, completed Dec 5, reassigned Dec 10 from Dimas -> Ayu.
        // Earliest post-completion event proves Dimas held the content at completion time.
        $contentOne = $this->insertContent([
            'title' => 'Konten Reassign Setelah Selesai',
            'created_date' => '2026-12-01',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->mktEditor->id,
            'creative_done_at' => '2026-12-05 14:00:00',
        ]);
        $this->insertEditorEvent($contentOne, (string) $this->crtEditor->id, (string) $this->mktEditor->id, '2026-12-10 09:00:00');

        // Content 2: no editor at completion (from_value = null on post-completion assignment to Ayu).
        $contentTwo = $this->insertContent([
            'title' => 'Konten Diassign Setelah Selesai',
            'created_date' => '2026-12-01',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->mktEditor->id,
            'creative_done_at' => '2026-12-05 15:00:00',
        ]);
        $this->insertEditorEvent($contentTwo, null, (string) $this->mktEditor->id, '2026-12-11 09:00:00');

        // Content 3: assigned to Dimas Dec 2, unassigned Dec 4, completed Dec 5 without editor.
        $contentThree = $this->insertContent([
            'title' => 'Konten Dilepas Sebelum Selesai',
            'created_date' => '2026-12-01',
            'creative_status' => 'creative:2',
            'editor_account_id' => null,
            'creative_done_at' => '2026-12-05 16:00:00',
        ]);
        $this->insertEditorEvent($contentThree, null, (string) $this->crtEditor->id, '2026-12-02 09:00:00');
        $this->insertEditorEvent($contentThree, (string) $this->crtEditor->id, null, '2026-12-04 09:00:00');

        $data = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12')
            ->assertOk()
            ->json('data');

        $itemsById = collect($data['items'])->keyBy('account_id');
        // Dimas: assigned Content 3 (1), completed Content 1 via from_value (1).
        $this->assertSame(1, $itemsById[$this->crtEditor->id]['assigned_count']);
        $this->assertSame(1, $itemsById[$this->crtEditor->id]['completed_count']);
        // Ayu: assigned Content 1 & Content 2 (2), completed 0.
        $this->assertSame(2, $itemsById[$this->mktEditor->id]['assigned_count']);
        $this->assertSame(0, $itemsById[$this->mktEditor->id]['completed_count']);

        // Content 2 (from_value=null) and Content 3 (unassigned before completion) are explicitly reported.
        $this->assertTrue($data['data_limitations']['has_limitations']);
        $this->assertSame(2, $data['data_limitations']['completed_without_editor_history_count']);
        $this->assertSame(0, $data['data_limitations']['contents_without_assignment_history_count']);
    }

    public function test_reports_missing_history_missing_completion_timestamp_and_invalid_event_account_without_assumptions(): void
    {
        // Add an Upload semantic status option (matching updated master status semantics) to ensure forward compatibility.
        DB::table('options')->insert([
            'id' => 'creative:6',
            'key' => 'creative',
            'label' => 'Upload',
            'semantic' => 'Upload',
            'sort' => 5,
            'archived' => false,
            'category' => 'Upload',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Content with current editor & creative_done_at, but ZERO assignment history in events.
        $this->insertContent([
            'title' => 'Konten Tanpa Histori Assignment',
            'created_date' => '2026-12-03',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->crtEditor->id,
            'creative_done_at' => '2026-12-04 12:00:00',
        ]);

        // 2. Content marked Done without creative_done_at (assigned via valid event).
        $doneNoTimestamp = $this->insertContent([
            'title' => 'Konten Done Tanpa Timestamp',
            'created_date' => '2026-12-03',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->mktEditor->id,
            'creative_done_at' => null,
        ]);
        $this->insertEditorEvent($doneNoTimestamp, null, (string) $this->mktEditor->id, '2026-12-03 10:00:00');

        // 3. Content marked Upload without creative_done_at (assigned via valid event).
        $uploadNoTimestamp = $this->insertContent([
            'title' => 'Konten Upload Tanpa Timestamp',
            'created_date' => '2026-12-04',
            'creative_status' => 'creative:6',
            'editor_account_id' => $this->mktEditor->id,
            'creative_done_at' => null,
        ]);
        $this->insertEditorEvent($uploadNoTimestamp, null, (string) $this->mktEditor->id, '2026-12-04 10:00:00');

        // 4. Invalid / unmapped assignment event targets (non-numeric and non-existent account ID).
        $invalidEventContent = $this->insertContent([
            'title' => 'Konten Event Tidak Valid',
            'created_date' => '2026-12-05',
            'creative_status' => 'creative:1',
            'editor_account_id' => null,
            'creative_done_at' => null,
        ]);
        $this->insertEditorEvent($invalidEventContent, null, 'bukan-angka', '2026-12-05 09:00:00');
        $this->insertEditorEvent($invalidEventContent, null, '999999', '2026-12-05 10:00:00');

        $data = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12')
            ->assertOk()
            ->json('data');

        // Dimas must NOT receive assumed assignment or completion counts.
        $itemsById = collect($data['items'])->keyBy('account_id');
        $this->assertFalse($itemsById->has($this->crtEditor->id));

        // Ayu only receives the 2 verified assignments, 0 completions (timestamps missing).
        $this->assertTrue($itemsById->has($this->mktEditor->id));
        $this->assertSame(2, $itemsById[$this->mktEditor->id]['assigned_count']);
        $this->assertSame(0, $itemsById[$this->mktEditor->id]['completed_count']);

        $this->assertTrue($data['data_limitations']['has_limitations']);
        $this->assertSame(1, $data['data_limitations']['contents_without_assignment_history_count']);
        $this->assertSame(1, $data['data_limitations']['completed_without_editor_history_count']);
        $this->assertSame(2, $data['data_limitations']['completed_without_timestamp_count']);
        $this->assertSame(2, $data['data_limitations']['invalid_assignment_event_count']);
        $this->assertCount(4, $data['data_limitations']['notes']);

        // Filtering directly on Dimas still surfaces Dimas's unattributable completion and missing assignment history.
        $dimasFiltered = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12&editor_ids[]='.$this->crtEditor->id)
            ->assertOk()
            ->json('data');

        $this->assertTrue($dimasFiltered['is_empty']);
        $this->assertSame([], $dimasFiltered['items']);
        $this->assertSame(1, $dimasFiltered['data_limitations']['contents_without_assignment_history_count']);
        $this->assertSame(1, $dimasFiltered['data_limitations']['completed_without_editor_history_count']);
        $this->assertSame(0, $dimasFiltered['data_limitations']['completed_without_timestamp_count']);
        $this->assertSame(0, $dimasFiltered['data_limitations']['invalid_assignment_event_count']);
    }

    public function test_retains_inactive_historical_editors_and_handles_null_and_non_eligible_divisions_explicitly(): void
    {
        $cInactive = $this->insertContent([
            'title' => 'Konten Eks Editor',
            'created_date' => '2026-12-01',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->crtInactive->id,
            'creative_done_at' => '2026-12-05 11:00:00',
        ]);
        $this->insertEditorEvent($cInactive, null, (string) $this->crtInactive->id, '2026-12-02 09:00:00');

        $cNoDiv = $this->insertContent([
            'title' => 'Konten Tanpa Divisi',
            'created_date' => '2026-12-01',
            'creative_status' => 'creative:1',
            'editor_account_id' => $this->noDivisionAccount->id,
            'creative_done_at' => null,
        ]);
        $this->insertEditorEvent($cNoDiv, null, (string) $this->noDivisionAccount->id, '2026-12-03 09:00:00');

        $cOps = $this->insertContent([
            'title' => 'Konten Divisi Operations',
            'created_date' => '2026-12-01',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->opsAccount->id,
            'creative_done_at' => '2026-12-06 14:00:00',
        ]);
        $this->insertEditorEvent($cOps, null, (string) $this->opsAccount->id, '2026-12-04 09:00:00');

        $data = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12')
            ->assertOk()
            ->json('data');

        $itemsById = collect($data['items'])->keyBy('account_id');
        $this->assertCount(3, $itemsById);

        // Inactive historical editor in Creative.
        $this->assertFalse($itemsById[$this->crtInactive->id]['is_active']);
        $this->assertSame('inactive', $itemsById[$this->crtInactive->id]['account_status']);
        $this->assertSame('Creative', $itemsById[$this->crtInactive->id]['division_label']);
        $this->assertSame('assigned', $itemsById[$this->crtInactive->id]['division_status']);
        $this->assertTrue($itemsById[$this->crtInactive->id]['is_eligible_division']);
        $this->assertSame(1, $itemsById[$this->crtInactive->id]['assigned_count']);
        $this->assertSame(1, $itemsById[$this->crtInactive->id]['completed_count']);

        // Null division account is not forced into Marketing or Creative.
        $this->assertNull($itemsById[$this->noDivisionAccount->id]['division_id']);
        $this->assertNull($itemsById[$this->noDivisionAccount->id]['division']);
        $this->assertSame('Tanpa divisi', $itemsById[$this->noDivisionAccount->id]['division_label']);
        $this->assertSame('unassigned', $itemsById[$this->noDivisionAccount->id]['division_status']);
        $this->assertFalse($itemsById[$this->noDivisionAccount->id]['is_eligible_division']);

        // Non-eligible division keeps its own division metadata and is flagged is_eligible_division=false.
        $this->assertSame($this->operations->id, $itemsById[$this->opsAccount->id]['division_id']);
        $this->assertSame('Operations', $itemsById[$this->opsAccount->id]['division_label']);
        $this->assertFalse($itemsById[$this->opsAccount->id]['is_eligible_division']);

        // Division rollup orders assigned divisions alphabetically and places "Tanpa divisi" last.
        $this->assertSame(['Creative', 'Operations', 'Tanpa divisi'], array_column($data['divisions'], 'label'));
        $this->assertNull($data['divisions'][2]['division_id']);

        // Filtering by Creative division excludes both null-division and Operations accounts, while retaining inactive Creative account.
        $filtered = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12&division_ids[]='.$this->creative->id)
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $filtered['items']);
        $this->assertSame($this->crtInactive->id, $filtered['items'][0]['account_id']);
    }

    public function test_applies_filters_wib_boundaries_workflow_endpoint_integration_and_excludes_archived(): void
    {
        // Use the actual SAV-39 workflow endpoint to assign Dimas on Dec 15 10:00:00 WIB.
        $workflowContent = Content::create([
            'title' => 'Video Dari Workflow Endpoint',
            'app' => 'app:1',
            'type' => 'Video',
            'created_date' => '2026-12-15',
            'script_status' => 'script:2',
            'creative_status' => 'creative:1',
            'qc_status' => 'qc:1',
            'priority' => 'priority:1',
            'archived' => false,
        ]);

        $this->actingAs($this->admin)
            ->patchJson("/api/creative-desk/contents/{$workflowContent->id}/editor", [
                'editor_account_id' => $this->crtEditor->id,
            ])
            ->assertOk();

        // Exact WIB start and end boundaries for December.
        $startBoundary = $this->insertContent([
            'title' => 'Batas Awal Desember',
            'app' => 'app:1',
            'type' => 'Video',
            'created_date' => '2026-12-01',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->crtEditor->id,
            'creative_done_at' => '2026-12-01 00:00:00',
        ]);
        $this->insertEditorEvent($startBoundary, null, (string) $this->crtEditor->id, '2026-12-01 00:00:00');

        $endBoundary = $this->insertContent([
            'title' => 'Batas Akhir Desember',
            'app' => 'app:2',
            'type' => 'Carousel',
            'created_date' => '2026-12-31',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->crtEditor->id,
            'creative_done_at' => '2026-12-31 23:59:59',
        ]);
        $this->insertEditorEvent($endBoundary, null, (string) $this->crtEditor->id, '2026-12-31 23:59:59');

        // Outside December by 1 second on both ends.
        $beforeDec = $this->insertContent([
            'title' => '1 Detik Sebelum Desember',
            'app' => 'app:1',
            'type' => 'Video',
            'created_date' => '2026-11-30',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->crtEditor->id,
            'creative_done_at' => '2026-11-30 23:59:59',
        ]);
        $this->insertEditorEvent($beforeDec, null, (string) $this->crtEditor->id, '2026-11-30 23:59:59');

        $afterDec = $this->insertContent([
            'title' => '1 Detik Sesudah Desember',
            'app' => 'app:1',
            'type' => 'Video',
            'created_date' => '2027-01-01',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->crtEditor->id,
            'creative_done_at' => '2027-01-01 00:00:00',
        ]);
        $this->insertEditorEvent($afterDec, null, (string) $this->crtEditor->id, '2027-01-01 00:00:00');

        // Archived content inside December must be excluded from both metrics.
        $archived = $this->insertContent([
            'title' => 'Konten Arsip',
            'app' => 'app:1',
            'type' => 'Video',
            'created_date' => '2026-12-10',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->crtEditor->id,
            'creative_done_at' => '2026-12-12 10:00:00',
            'archived' => true,
        ]);
        $this->insertEditorEvent($archived, null, (string) $this->crtEditor->id, '2026-12-10 10:00:00');

        // Full December default: 3 assigned (workflow + startBoundary + endBoundary), 2 completed (start + end).
        $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT)
            ->assertOk()
            ->assertJsonPath('data.items.0.assigned_count', 3)
            ->assertJsonPath('data.items.0.completed_count', 2);

        // Date range + apps + types + statuses filter: only startBoundary matches.
        $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?date_from=2026-12-01&date_to=2026-12-20&apps[]=app:1&types[]=Video&statuses[]=creative:2')
            ->assertOk()
            ->assertJsonPath('data.filter.mode', 'date_range')
            ->assertJsonPath('data.items.0.assigned_count', 1)
            ->assertJsonPath('data.items.0.completed_count', 1);
    }

    public function test_pagination_slices_items_while_preserving_full_summary_and_handles_out_of_range_page(): void
    {
        foreach ([$this->mktEditor, $this->crtEditor, $this->crtInactive] as $index => $editor) {
            $contentId = $this->insertContent([
                'title' => 'Konten Paginasi #'.$index,
                'created_date' => '2026-12-02',
                'creative_status' => 'creative:2',
                'editor_account_id' => $editor->id,
                'creative_done_at' => '2026-12-05 12:00:00',
            ]);
            $this->insertEditorEvent($contentId, null, (string) $editor->id, '2026-12-03 09:00:00');
        }

        // Page 1 (per_page=2): Ayu Marketing, Dimas Creative.
        $pageOne = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12&per_page=2&page=1')
            ->assertOk()
            ->json('data');

        $this->assertFalse($pageOne['is_empty']);
        $this->assertSame(['Ayu Marketing', 'Dimas Creative'], array_column($pageOne['items'], 'fullname'));
        $this->assertSame([
            'current_page' => 1,
            'per_page' => 2,
            'total' => 3,
            'last_page' => 2,
            'from' => 1,
            'to' => 2,
        ], $pageOne['pagination']);
        $this->assertSame(3, $pageOne['summary']['total_editors']);
        $this->assertSame(3, $pageOne['summary']['assigned_total']);
        $this->assertSame(3, $pageOne['summary']['completed_total']);

        // Page 2 (per_page=2): Sinta Eks Creative.
        $pageTwo = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12&per_page=2&page=2')
            ->assertOk()
            ->json('data');

        $this->assertSame(['Sinta Eks Creative'], array_column($pageTwo['items'], 'fullname'));
        $this->assertSame([
            'current_page' => 2,
            'per_page' => 2,
            'total' => 3,
            'last_page' => 2,
            'from' => 3,
            'to' => 3,
        ], $pageTwo['pagination']);
        $this->assertSame(3, $pageTwo['summary']['total_editors']);

        // Out-of-range page returns empty items with null from/to while preserving full total/summary.
        $outOfRange = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12&per_page=2&page=5')
            ->assertOk()
            ->json('data');

        $this->assertFalse($outOfRange['is_empty']);
        $this->assertSame([], $outOfRange['items']);
        $this->assertSame([
            'current_page' => 5,
            'per_page' => 2,
            'total' => 3,
            'last_page' => 2,
            'from' => null,
            'to' => null,
        ], $outOfRange['pagination']);
        $this->assertSame(3, $outOfRange['summary']['total_editors']);
    }

    public function test_endpoint_is_read_only_and_matches_direct_sql_counts(): void
    {
        $c1 = $this->insertContent([
            'title' => 'SQL Check 1',
            'created_date' => '2026-12-01',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->crtEditor->id,
            'creative_done_at' => '2026-12-04 10:00:00',
        ]);
        $this->insertEditorEvent($c1, null, (string) $this->crtEditor->id, '2026-12-02 09:00:00');

        $c2 = $this->insertContent([
            'title' => 'SQL Check 2',
            'created_date' => '2026-12-02',
            'creative_status' => 'creative:1',
            'editor_account_id' => $this->crtEditor->id,
            'creative_done_at' => null,
        ]);
        $this->insertEditorEvent($c2, null, (string) $this->crtEditor->id, '2026-12-03 09:00:00');

        $contentsBefore = DB::table('contents')->orderBy('id')->get()->toArray();
        $eventsBefore = DB::table('events')->orderBy('id')->get()->toArray();

        $response = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12')
            ->assertOk()
            ->json('data');

        // Strictly read-only: contents and events remain untouched.
        $this->assertEquals($contentsBefore, DB::table('contents')->orderBy('id')->get()->toArray());
        $this->assertEquals($eventsBefore, DB::table('events')->orderBy('id')->get()->toArray());

        // Direct SQL cross-check.
        $sqlAssigned = (int) DB::table('events')
            ->join('contents', 'contents.id', '=', 'events.content_id')
            ->where('contents.archived', false)
            ->where('events.field', CreativeDeskDashboardFilter::EVENT_FIELD_EDITOR)
            ->where('events.to_value', (string) $this->crtEditor->id)
            ->whereBetween('events.at', ['2026-12-01 00:00:00', '2026-12-31 23:59:59'])
            ->selectRaw('COUNT(DISTINCT events.content_id) as total')
            ->value('total');

        $sqlCompleted = (int) DB::table('contents')
            ->where('archived', false)
            ->where('editor_account_id', $this->crtEditor->id)
            ->whereBetween('creative_done_at', ['2026-12-01 00:00:00', '2026-12-31 23:59:59'])
            ->count();

        $this->assertSame($sqlAssigned, $response['items'][0]['assigned_count']);
        $this->assertSame($sqlCompleted, $response['items'][0]['completed_count']);
    }

    public function test_same_second_tie_break_and_division_transfer_preserve_historical_contributions(): void
    {
        $contentId = $this->insertContent([
            'title' => 'Konten Tie Break Detik Sama',
            'created_date' => '2026-12-01',
            'creative_status' => 'creative:2',
            'editor_account_id' => $this->mktEditor->id,
            'creative_done_at' => '2026-12-05 14:00:00',
        ]);

        // Two consecutive events in the exact same second; higher id (mktEditor) must win completion deterministically.
        $this->insertEditorEvent($contentId, null, (string) $this->crtEditor->id, '2026-12-05 14:00:00');
        $this->insertEditorEvent($contentId, (string) $this->crtEditor->id, (string) $this->mktEditor->id, '2026-12-05 14:00:00');

        $initial = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12')
            ->assertOk()
            ->json('data');

        $itemsById = collect($initial['items'])->keyBy('account_id');
        $this->assertSame(1, $itemsById[$this->crtEditor->id]['assigned_count']);
        $this->assertSame(0, $itemsById[$this->crtEditor->id]['completed_count']);
        $this->assertSame(1, $itemsById[$this->mktEditor->id]['assigned_count']);
        $this->assertSame(1, $itemsById[$this->mktEditor->id]['completed_count']);

        // Transferring mktEditor to Creative keeps historical counts intact while reflecting updated division metadata.
        $this->mktEditor->update(['division_id' => $this->creative->id]);

        $afterTransfer = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12&editor_ids[]='.$this->mktEditor->id)
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $afterTransfer['items']);
        $this->assertSame($this->creative->id, $afterTransfer['items'][0]['division_id']);
        $this->assertSame('Creative', $afterTransfer['items'][0]['division_label']);
        $this->assertSame(1, $afterTransfer['items'][0]['assigned_count']);
        $this->assertSame(1, $afterTransfer['items'][0]['completed_count']);

        // Clearing mktEditor's division later also preserves historical counts and surfaces "Tanpa divisi".
        $this->mktEditor->update(['division_id' => null]);

        $afterNullDivision = $this->actingAs($this->admin)
            ->getJson(self::ENDPOINT.'?month=2026-12&editor_ids[]='.$this->mktEditor->id)
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $afterNullDivision['items']);
        $this->assertNull($afterNullDivision['items'][0]['division_id']);
        $this->assertNull($afterNullDivision['items'][0]['division']);
        $this->assertSame('Tanpa divisi', $afterNullDivision['items'][0]['division_label']);
        $this->assertSame('unassigned', $afterNullDivision['items'][0]['division_status']);
        $this->assertSame(1, $afterNullDivision['items'][0]['assigned_count']);
        $this->assertSame(1, $afterNullDivision['items'][0]['completed_count']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertContent(array $overrides = []): int
    {
        $now = now();

        return (int) DB::table('contents')->insertGetId(array_merge([
            'title' => 'Konten Uji',
            'app' => 'app:1',
            'type' => 'Video',
            'type_no' => null,
            'created_date' => '2026-12-01',
            'upload_date' => '2026-12-20',
            'script_status' => 'script:2',
            'talent_status' => 'talent:1',
            'talent_name' => null,
            'creative_status' => 'creative:1',
            'qc_status' => 'qc:1',
            'priority' => 'priority:1',
            'link' => null,
            'notes' => null,
            'sheet' => null,
            'marketing_user_id' => $this->mktEditor->id,
            'editor_account_id' => null,
            'script_ready_at' => null,
            'talent_done_at' => null,
            'creative_done_at' => null,
            'link_at' => null,
            'qc_at' => null,
            'published_url' => null,
            'published_date' => null,
            'published_by' => null,
            'archived' => false,
            'revision' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function insertEditorEvent(int $contentId, ?string $fromValue, ?string $toValue, string $at): int
    {
        return (int) DB::table('events')->insertGetId([
            'content_id' => $contentId,
            'user_id' => $this->admin->id,
            'field' => CreativeDeskDashboardFilter::EVENT_FIELD_EDITOR,
            'from_value' => $fromValue,
            'to_value' => $toValue,
            'reason' => null,
            'at' => $at,
        ]);
    }
}
