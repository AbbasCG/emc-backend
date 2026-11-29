<?php

namespace Tests\Feature;

use App\Jobs\SendLoggedEmailJob;
use App\Models\Department;
use App\Models\NotificationPreference;
use App\Models\PlatformNotification;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\TicketActivityLog;
use App\Models\UserPageAccessOverride;
use App\Models\User;
use Database\Seeders\ImpersonatePermissionSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\GrantsTicketReviewPermissions;
use Tests\TestCase;

/**
 * The bell for assignments of TASKS and operations TICKETS:
 *
 *   task assigned / re-assigned              -> the new assignee                          task_assigned
 *   assignee accepts a task / ticket         -> whoever assigned it in the CURRENT round  task_accepted / ticket_accepted
 *   assignee declines a task / ticket        -> whoever assigned it in the CURRENT round  task_rejected / ticket_rejected_by_assignee
 *   ticket rejected by management            -> the ticket's submitter                    ticket_rejected_by_admin
 *
 * (A ticket's assignment to its assignee, operations_ticket_assigned, already existed: its once-per-event behaviour is re-checked here.)
 * Every action goes through the real endpoints, so authorization and workflow are in the path; nothing is sent by e-mail.
 */
class AssignmentBellNotificationsTest extends TestCase
{
    use GrantsTicketReviewPermissions;
    use RefreshDatabase;

    private Department $dept;

    private User $admin;          // global: assigns tasks, approves / rejects tickets

    private User $ops;            // a second global actor (operations_manager)

    private User $root;           // super_admin: the only other role that may answer FOR an assignee through the management route

    private User $leader;         // leads the department: manages its tickets

    private User $alice;          // assignee

    private User $bob;            // assignee

    private User $submitter;      // reported the ticket

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        Queue::fake([SendLoggedEmailJob::class]);
        $this->seed([RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class, ImpersonatePermissionSeeder::class]);

        $this->dept = Department::create(['name' => 'Dept '.Str::random(5), 'name_ar' => 'إدارة التقنية', 'slug' => 'dept-'.Str::random(8), 'status' => 'active', 'is_active' => true]);
        $this->admin = $this->user('admin', ['name' => 'المدير العام']);
        $this->ops = $this->user('operations_manager', ['name' => 'مدير العمليات']);
        $this->root = $this->user('super_admin', ['name' => 'المدير الأعلى']);
        $this->leader = $this->user('programs_manager', ['name' => 'قائد الإدارة']);
        $this->dept->update(['leader_id' => $this->leader->id]);
        $this->alice = $this->user('volunteer', ['name' => 'أليس']);
        $this->bob = $this->user('volunteer', ['name' => 'بوب']);
        $this->submitter = $this->user('student', ['name' => 'مقدّم التذكرة']);
        // Ticket eligibility is department membership (TicketAccess::eligibleAssigneesQuery).
        $this->dept->users()->attach([$this->alice->id, $this->bob->id]);
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    private function user(string $role, array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true, 'email' => Str::random(8).'@example.test'], $over));
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user->fresh());

        return $this;
    }

    private function bell(User $user, string $type)
    {
        return PlatformNotification::where('user_id', $user->id)->where('type', $type)->orderBy('id')->get();
    }

    private function bellCount(User $user): int
    {
        return PlatformNotification::where('user_id', $user->id)->count();
    }

    /** The board is left out of every role by default and reached by an explicit page grant. */
    private function grantBoard(User ...$users): void
    {
        foreach ($users as $u) {
            UserPageAccessOverride::create(['user_id' => $u->id, 'page_key' => 'operations.board', 'state' => 'allow', 'granted_by' => $this->root->id]);
        }
    }

    private function createTask(User $by, array $body = []): Task
    {
        $res = $this->as($by)->postJson('/api/admin/tasks', array_merge([
            'title' => 'إعداد تقرير الربع', 'department_id' => $this->dept->id, 'priority' => 'medium',
        ], $body))->assertCreated();

        return Task::findOrFail($res->json('data.id'));
    }

    private function reassignTask(User $by, Task $task, User $to)
    {
        return $this->as($by)->postJson("/api/admin/tasks/{$task->id}/reassign", ['assigned_to' => $to->id]);
    }

    private function myWork(User $as, Task $task, string $action, array $body = [])
    {
        return $this->as($as)->postJson("/api/my-work/tasks/{$task->id}/{$action}", $body);
    }

    private function ticket(array $over = []): Ticket
    {
        return Ticket::create(array_merge([
            'ticket_number' => 'EMC-TCK-'.Str::random(8),
            'title' => 'تعطل بوابة الدفع الإلكتروني',
            'description' => 'لا يمكن إتمام الدفع من صفحة الدورات منذ صباح اليوم.',
            'ticket_category' => 'OLD_ISSUE', 'priority' => 'HIGH',
            'department_id' => $this->dept->id,
            'created_by_id' => $this->submitter->id, 'created_by_name' => $this->submitter->name,
            'status' => 'PENDING_APPROVAL',
        ], $over));
    }

    private function approve(Ticket $t, ?User $assignee, ?User $as = null)
    {
        return $this->as($as ?? $this->leader)->postJson("/api/v1/tickets/{$t->id}/approve", array_filter([
            'sla_hours' => 24, 'task_scope' => 'simple', 'task_points' => 30, 'estimated_hours' => 2, 'assigned_to_id' => $assignee?->id,
        ]));
    }

    private function reassignTicket(Ticket $t, User $to, User $as)
    {
        return $this->as($as)->postJson("/api/v1/tickets/{$t->id}/reassign", ['assigned_to_id' => $to->id, 'task_scope' => 'simple', 'task_points' => 30, 'estimated_hours' => 2]);
    }

    private function assignedTicket(?User $assignee = null, ?User $approver = null): Ticket
    {
        $t = $this->ticket();
        $this->approve($t, $assignee ?? $this->alice, $approver)->assertOk();

        return $t->fresh();
    }

    // ═══ 1. A task is assigned ═══════════════════════════════════════════════

    public function test_creating_a_task_with_an_assignee_tells_only_that_assignee_once_with_a_link_and_the_assigners_name(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);

        $n = $this->bell($this->alice, 'task_assigned')->sole();
        $this->assertSame('أُسندت إليك مهمة', $n->title);
        $this->assertStringContainsString('المدير العام', $n->message);
        $this->assertStringContainsString('إعداد تقرير الربع', $n->message);
        $this->assertSame('task', $n->entity_type);
        $this->assertSame($task->id, (int) $n->entity_id);
        $this->assertSame('/dashboard/admin/tasks/my', $n->action_url);
        $this->assertSame($this->admin->id, (int) $n->created_by);
        $this->assertSame(0, $this->bellCount($this->bob), 'nobody else is told');
        $this->assertSame(0, $this->bellCount($this->admin));
        $this->assertSame($this->admin->id, (int) Task::find($task->id)->assigned_by_id);
        $this->assertNotNull(Task::find($task->id)->getAttribute('assigned_at'));
    }

    public function test_no_notice_without_an_assignee_for_oneself_or_for_an_inactive_account(): void
    {
        $this->createTask($this->admin);                                            // nobody assigned
        $this->createTask($this->admin, ['assigned_to' => $this->admin->id]);       // to themselves
        $gone = $this->user('volunteer', ['is_active' => false]);
        $this->createTask($this->admin, ['assigned_to' => $gone->id]);              // inactive

        $this->assertSame(0, PlatformNotification::where('type', 'task_assigned')->count());
    }

    public function test_a_collective_task_tells_each_member_once(): void
    {
        $this->createTask($this->admin, ['assigned_users' => [$this->alice->id, $this->bob->id]]);

        $this->assertCount(1, $this->bell($this->alice, 'task_assigned'));
        $this->assertCount(1, $this->bell($this->bob, 'task_assigned'));
        $this->assertSame(2, PlatformNotification::where('type', 'task_assigned')->count(), 'the parent has no assignee, so nobody is told for it');
    }

    public function test_a_collective_task_the_way_the_form_sends_it_still_tells_the_first_member_once(): void
    {
        // the real form also sends the first member as the parent's assigned_to
        $this->createTask($this->admin, ['assigned_to' => $this->alice->id, 'assigned_users' => [$this->alice->id, $this->bob->id]]);

        $this->assertCount(1, $this->bell($this->alice, 'task_assigned'), 'one notice for her own task, none for the container');
        $this->assertCount(1, $this->bell($this->bob, 'task_assigned'));
        $this->assertSame(2, PlatformNotification::where('type', 'task_assigned')->count());
    }

    public function test_a_task_that_needs_no_acceptance_does_not_promise_an_accept_button(): void
    {
        $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);
        $this->assertStringContainsString('بانتظار قبولك', $this->bell($this->alice, 'task_assigned')->sole()->message);

        // born accepted (a meeting action item, an automation rule): there is nothing to accept or decline
        $this->app['auth']->forgetGuards();
        Task::create(['title' => 'بند اجتماع', 'department_id' => $this->dept->id, 'assigned_to' => $this->bob->id, 'created_by' => $this->admin->id,
            'priority' => 'medium', 'status' => 'planning']);

        $message = $this->bell($this->bob, 'task_assigned')->sole()->message;
        $this->assertStringNotContainsString('بانتظار قبولك', $message);
        $this->assertStringContainsString('بند اجتماع', $message);
    }

    public function test_a_writer_outside_a_request_can_state_who_is_assigning(): void
    {
        $this->app['auth']->forgetGuards();   // a queue worker: no request user

        // the AI assistant acts for the person who asked
        $viaAi = \App\Services\AssignmentNotifier::actingAs($this->admin->id, fn () => Task::create(['title' => 'من المساعد', 'department_id' => $this->dept->id,
            'assigned_to' => $this->alice->id, 'created_by' => $this->admin->id, 'priority' => 'medium', 'status' => 'open', 'acceptance_status' => 'pending']));
        $this->assertSame($this->admin->id, (int) $viaAi->fresh()->assigned_by_id);
        $this->assertStringContainsString('المدير العام', $this->bell($this->alice, 'task_assigned')->sole()->message);

        // ...and assigning to oneself through it does not ping the person who asked
        \App\Services\AssignmentNotifier::actingAs($this->admin->id, fn () => Task::create(['title' => 'لنفسي', 'department_id' => $this->dept->id,
            'assigned_to' => $this->admin->id, 'created_by' => $this->admin->id, 'priority' => 'medium', 'status' => 'open']));
        $this->assertCount(0, $this->bell($this->admin, 'task_assigned'));

        // an automation rule has no human behind it: no assigner is recorded
        $viaRule = \App\Services\AssignmentNotifier::actingAs(null, fn () => Task::create(['title' => 'قاعدة آلية', 'assigned_to' => $this->bob->id,
            'status' => 'open', 'created_by' => $this->ops->id]));
        $this->assertNull($viaRule->fresh()->assigned_by_id);

        // the scope closes: nothing leaks into later writes
        $this->assertNull(\App\Services\AssignmentNotifier::actorId());
    }

    public function test_reassigning_by_a_different_person_tells_the_new_assignee_and_records_that_person_as_the_assigner(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);

        $this->reassignTask($this->ops, $task, $this->bob)->assertOk();

        $n = $this->bell($this->bob, 'task_assigned')->sole();
        $this->assertStringContainsString('مدير العمليات', $n->message);
        $this->assertSame($this->ops->id, (int) Task::find($task->id)->assigned_by_id, 'the round now belongs to the person who reassigned');
        $this->assertCount(1, $this->bell($this->alice, 'task_assigned'), 'the previous assignee is not told again');
    }

    public function test_an_edit_that_changes_nothing_about_the_assignment_sends_nothing(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);

        $this->as($this->admin)->patchJson("/api/admin/tasks/{$task->id}", ['title' => 'عنوان جديد', 'assigned_to' => $this->alice->id])->assertOk();
        $this->as($this->admin)->patchJson("/api/admin/tasks/{$task->id}", ['priority' => 'urgent'])->assertOk();

        $this->assertCount(1, $this->bell($this->alice, 'task_assigned'));
    }

    // ═══ 2. A task is accepted or declined ═══════════════════════════════════

    public function test_accepting_tells_the_assigner_of_the_current_round_not_the_first_one(): void
    {
        $this->grantBoard($this->ops);
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);
        $this->reassignTask($this->ops, $task, $this->bob)->assertOk();

        $this->myWork($this->bob, $task, 'accept')->assertOk();

        $n = $this->bell($this->ops, 'task_accepted')->sole();
        $this->assertSame('قبل المكلّف المهمة', $n->title);
        $this->assertStringContainsString('بوب', $n->message);
        $this->assertStringContainsString('إعداد تقرير الربع', $n->message);
        $this->assertSame('/dashboard/operations/board', $n->action_url);
        $this->assertCount(0, $this->bell($this->admin, 'task_accepted'), 'the first assigner is not the one who handed it over now');
    }

    public function test_declining_tells_the_current_assigner_with_the_reason_when_they_manage_the_task(): void
    {
        $this->grantBoard($this->admin);
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);

        $this->myWork($this->alice, $task, 'reject', ['reason' => 'لدي التزام آخر هذا الأسبوع'])->assertOk();

        $n = $this->bell($this->admin, 'task_rejected')->sole();
        $this->assertSame('اعتذر المكلّف عن المهمة', $n->title);
        $this->assertStringContainsString('أليس', $n->message);
        $this->assertStringContainsString('لدي التزام آخر هذا الأسبوع', $n->message);
        $this->assertSame('/dashboard/operations/board', $n->action_url);
    }

    public function test_the_reason_is_left_out_when_the_assigner_can_no_longer_manage_the_task(): void
    {
        // a department leader who held the write permissions through their role when they assigned the task ...
        $this->grantToRole('department_manager', 'tasks.create');
        $this->grantToRole('department_manager', 'tasks.assign');
        $mgr = $this->user('department_manager');
        $this->dept->update(['leader_id' => $mgr->id]);
        $task = $this->createTask($mgr, ['assigned_to' => $this->alice->id]);
        // ... and have lost them by the time the assignee declines
        \App\Models\Role::where('name', 'department_manager')->firstOrFail()->revokePermission('tasks.create');
        \App\Models\Role::where('name', 'department_manager')->firstOrFail()->revokePermission('tasks.assign');
        $mgr->flushPermissionCache();

        $this->myWork($this->alice, $task, 'reject', ['reason' => 'سبب خاص جدًا'])->assertOk();

        $n = $this->bell($mgr, 'task_rejected')->sole();
        $this->assertStringNotContainsString('سبب خاص جدًا', $n->message, 'a reason is shown only to someone who may read it');
        $this->assertStringContainsString('أليس', $n->message);
    }

    public function test_a_repeated_request_and_the_other_route_do_not_notify_twice(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);

        $this->myWork($this->alice, $task, 'accept')->assertOk();
        $this->myWork($this->alice, $task, 'accept')->assertStatus(409);                       // the same request again
        $this->as($this->root)->postJson("/api/admin/tasks/{$task->id}/accept")->assertOk();   // the management route: already accepted
        $this->myWork($this->alice, $task, 'reject', ['reason' => 'لا أستطيع'])->assertStatus(409);

        $this->assertCount(1, $this->bell($this->admin, 'task_accepted'));
        $this->assertCount(0, $this->bell($this->admin, 'task_rejected'));
    }

    public function test_the_management_route_announces_a_real_decision_once(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);

        // the super admin declines FOR the assignee through the management route, twice
        $this->as($this->root)->postJson("/api/admin/tasks/{$task->id}/reject", ['reason' => 'خارج الاختصاص'])->assertOk();
        $this->as($this->root)->postJson("/api/admin/tasks/{$task->id}/reject", ['reason' => 'خارج الاختصاص'])->assertOk();

        $this->assertCount(1, $this->bell($this->admin, 'task_rejected'));
    }

    public function test_a_new_assignment_round_notifies_again_even_for_the_same_person(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);
        $this->myWork($this->alice, $task, 'reject', ['reason' => 'مشغولة'])->assertOk();

        // reassigned to the SAME person after her apology: she is asked to accept again, by another manager
        $this->reassignTask($this->ops, $task, $this->alice)->assertOk();
        $this->myWork($this->alice, $task, 'accept')->assertOk();

        $this->assertCount(2, $this->bell($this->alice, 'task_assigned'), 'a new round is a new event');
        $this->assertCount(1, $this->bell($this->admin, 'task_rejected'));
        $this->assertCount(1, $this->bell($this->ops, 'task_accepted'));
        $this->assertCount(0, $this->bell($this->admin, 'task_accepted'));
    }

    public function test_a_refused_or_invalid_action_creates_nothing(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);
        $before = PlatformNotification::count();

        $this->myWork($this->alice, $task, 'reject', [])->assertStatus(422);                      // no reason
        $this->myWork($this->bob, $task, 'accept')->assertNotFound();                             // not the assignee
        $this->myWork($this->bob, $task, 'reject', ['reason' => 'ليست لي'])->assertNotFound();
        $this->reassignTask($this->alice, $task, $this->bob)->assertForbidden();                   // no permission to assign
        $this->as($this->admin)->postJson('/api/admin/tasks', ['title' => 'x', 'department_id' => $this->dept->id, 'assigned_to' => 999999])->assertStatus(422);

        $this->assertSame($before, PlatformNotification::count(), 'no failed action leaves a notification behind');
        $this->assertSame('pending', $task->fresh()->acceptance_status);
    }

    public function test_a_task_assigned_before_the_round_was_recorded_notifies_nobody_on_the_decision(): void
    {
        // an assignment from before this change: nobody can say who handed it over
        $task = Task::create(['title' => 'مهمة قديمة', 'department_id' => $this->dept->id, 'assigned_to' => $this->alice->id, 'created_by' => $this->admin->id,
            'priority' => 'medium', 'status' => 'planning', 'acceptance_status' => 'pending']);
        $this->assertNull(Task::find($task->id)->assigned_by_id);

        $this->myWork($this->alice, $task, 'accept')->assertOk();

        $this->assertSame(0, PlatformNotification::whereIn('type', ['task_accepted', 'task_rejected'])->count());
    }

    public function test_the_assigner_pressing_the_button_for_the_assignee_is_not_told(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);

        $this->as($this->admin)->postJson("/api/admin/tasks/{$task->id}/accept")->assertOk();

        $this->assertSame('accepted', $task->fresh()->acceptance_status);
        $this->assertCount(0, $this->bell($this->admin, 'task_accepted'));
    }

    public function test_the_task_notices_respect_the_users_own_in_app_choice(): void
    {
        NotificationPreference::create(['user_id' => $this->admin->id, 'channel' => 'in_app', 'type' => 'task_accepted', 'enabled' => false]);
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);

        $this->myWork($this->alice, $task, 'accept')->assertOk();

        $this->assertCount(0, $this->bell($this->admin, 'task_accepted'));
    }

    // ═══ 3. The bell itself ══════════════════════════════════════════════════

    public function test_the_notice_reaches_the_bell_updates_the_unread_counter_and_the_link_opens_for_the_recipient(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);

        $list = $this->as($this->alice)->getJson('/api/notifications')->assertOk();
        $this->assertSame(1, $list->json('unread_count'));
        $item = collect($list->json('data'))->firstWhere('type', 'task_assigned');
        $this->assertNotNull($item);
        $this->assertSame('/dashboard/admin/tasks/my', $item['action_url']);
        $this->assertSame(1, $this->as($this->alice)->getJson('/api/notifications/unread-count')->json('count') ?? $this->as($this->alice)->getJson('/api/notifications/unread-count')->json('unread_count'));

        // the page behind the link answers for the recipient: «مهامي» lists the task
        $mine = $this->as($this->alice)->getJson('/api/my-work/tasks')->assertOk();
        $this->assertContains($task->id, collect($mine->json('data'))->pluck('id')->map(fn ($i) => (int) $i)->all());

        // reading it clears the counter
        $this->as($this->alice)->putJson("/api/notifications/{$item['id']}/read")->assertOk();
        $this->assertSame(0, $this->as($this->alice)->getJson('/api/notifications')->json('unread_count'));

        // the assigner's bell and counter move when the assignee answers, and the board behind the link opens for them
        $this->grantBoard($this->admin);
        $this->myWork($this->alice, $task, 'accept')->assertOk();
        $this->assertSame(1, $this->as($this->admin)->getJson('/api/notifications')->json('unread_count'));
        $this->assertSame('/dashboard/operations/board', collect($this->as($this->admin)->getJson('/api/notifications')->json('data'))->firstWhere('type', 'task_accepted')['action_url']);
        $this->as($this->admin)->getJson('/api/operations/work-board')->assertOk();
    }

    // ═══ 4. Operations tickets ═══════════════════════════════════════════════

    public function test_the_ticket_assignment_notice_still_arrives_once_on_every_path(): void
    {
        $t = $this->ticket();
        $this->approve($t, $this->alice)->assertOk();                      // approve with an assignee
        $this->reassignTicket($t, $this->bob, $this->leader)->assertOk();  // reassign
        $this->as($this->leader)->postJson('/api/v1/tickets/bulk', ['action' => 'reassign', 'ticket_ids' => [$t->id], 'assigned_to_id' => $this->alice->id, 'task_scope' => 'simple', 'task_points' => 30, 'estimated_hours' => 2])->assertOk();  // bulk

        $this->assertCount(2, $this->bell($this->alice, 'operations_ticket_assigned'), 'once per assignment event, A -> B -> A');
        $this->assertCount(1, $this->bell($this->bob, 'operations_ticket_assigned'));
    }

    public function test_accepting_a_ticket_tells_whoever_assigned_it_in_the_current_round(): void
    {
        $t = $this->assignedTicket($this->alice, $this->leader);            // the leader approved and assigned
        $this->reassignTicket($t, $this->bob, $this->admin)->assertOk();    // then the admin handed it to Bob

        $this->as($this->bob)->postJson("/api/v1/tickets/{$t->id}/accept-task")->assertOk();

        $n = $this->bell($this->admin, 'ticket_accepted')->sole();
        $this->assertSame('قبل المكلّف التذكرة', $n->title);
        $this->assertStringContainsString('بوب', $n->message);
        $this->assertStringContainsString($t->ticket_number, $n->message);
        $this->assertSame("/dashboard/tickets/{$t->id}", $n->action_url);
        $this->assertCount(0, $this->bell($this->leader, 'ticket_accepted'), 'the earlier assigner is not the one of this round');
        $this->assertSame('IN_PROGRESS', $t->fresh()->status);
    }

    public function test_declining_a_ticket_tells_the_assigner_with_the_reason_they_may_read(): void
    {
        $t = $this->assignedTicket($this->alice, $this->leader);

        $this->as($this->alice)->postJson("/api/v1/tickets/{$t->id}/reject-task", ['assignee_rejection_reason' => 'لا أملك صلاحية الوصول إلى النظام المعني'])->assertOk();

        $n = $this->bell($this->leader, 'ticket_rejected_by_assignee')->sole();
        $this->assertSame('اعتذر المكلّف عن التذكرة', $n->title);
        $this->assertStringContainsString('أليس', $n->message);
        $this->assertStringContainsString('لا أملك صلاحية الوصول إلى النظام المعني', $n->message);
        $this->assertSame("/dashboard/tickets/{$t->id}", $n->action_url);
    }

    public function test_a_new_ticket_round_after_a_decline_notifies_the_new_assigner(): void
    {
        $t = $this->assignedTicket($this->alice, $this->leader);
        $this->as($this->alice)->postJson("/api/v1/tickets/{$t->id}/reject-task", ['assignee_rejection_reason' => 'مشغولة هذا الأسبوع'])->assertOk();

        $this->reassignTicket($t, $this->bob, $this->admin)->assertOk();
        $this->as($this->bob)->postJson("/api/v1/tickets/{$t->id}/accept-task")->assertOk();

        $this->assertCount(1, $this->bell($this->leader, 'ticket_rejected_by_assignee'));
        $this->assertCount(1, $this->bell($this->admin, 'ticket_accepted'));
        $this->assertCount(0, $this->bell($this->leader, 'ticket_accepted'));
    }

    public function test_a_repeated_ticket_decision_or_a_refused_one_notifies_nobody_more(): void
    {
        $t = $this->assignedTicket($this->alice, $this->leader);
        $before = PlatformNotification::whereIn('type', ['ticket_accepted', 'ticket_rejected_by_assignee'])->count();

        $this->as($this->alice)->postJson("/api/v1/tickets/{$t->id}/reject-task", ['assignee_rejection_reason' => 'غير قصير'])->assertOk();
        $afterFirst = PlatformNotification::where('type', 'ticket_rejected_by_assignee')->count();
        $this->as($this->alice)->postJson("/api/v1/tickets/{$t->id}/reject-task", ['assignee_rejection_reason' => 'غير قصير'])->assertStatus(409);     // again
        $this->as($this->alice)->postJson("/api/v1/tickets/{$t->id}/accept-task")->assertStatus(409);                                                     // wrong state
        $this->as($this->bob)->postJson("/api/v1/tickets/{$t->id}/accept-task")->assertForbidden();                                                       // not the assignee
        $this->as($this->alice)->postJson("/api/v1/tickets/{$t->id}/reject-task", [])->assertStatus(409);

        $this->assertSame($before + 1, PlatformNotification::whereIn('type', ['ticket_accepted', 'ticket_rejected_by_assignee'])->count());
        $this->assertSame(1, $afterFirst);

        // a missing reason is a validation error and creates nothing
        $t2 = $this->assignedTicket($this->bob, $this->leader);
        $count = PlatformNotification::count();
        $this->as($this->bob)->postJson("/api/v1/tickets/{$t2->id}/reject-task", [])->assertStatus(422);
        $this->assertSame($count, PlatformNotification::count());
    }

    public function test_a_ticket_assigned_with_no_recorded_assigner_notifies_nobody_on_the_decision(): void
    {
        $t = $this->ticket(['status' => 'ASSIGNED', 'assigned_to_id' => $this->alice->id]);   // no APPROVED_AND_ASSIGNED / REASSIGNED row
        $this->assertNull(\App\Services\AssignmentNotifier::currentAssignmentRow($t->id));

        $this->as($this->alice)->postJson("/api/v1/tickets/{$t->id}/accept-task")->assertOk();

        $this->assertSame(0, PlatformNotification::where('type', 'ticket_accepted')->count());
    }

    public function test_the_ticket_assigner_who_answers_for_the_assignee_is_not_told(): void
    {
        $t = $this->assignedTicket($this->alice, $this->admin);

        // a global actor may act as the assignee (TicketAccess::isAssignee): they handed it over, so they know
        $this->as($this->admin)->postJson("/api/v1/tickets/{$t->id}/accept-task")->assertOk();

        $this->assertSame('IN_PROGRESS', $t->fresh()->status);
        $this->assertCount(0, $this->bell($this->admin, 'ticket_accepted'));
    }

    // ═══ 5. Management rejects a ticket ══════════════════════════════════════

    public function test_rejecting_a_ticket_tells_its_submitter_with_the_reason_and_a_link_that_opens_for_them(): void
    {
        $t = $this->ticket();

        $this->as($this->leader)->postJson("/api/v1/tickets/{$t->id}/reject", ['admin_rejection_reason' => 'البلاغ مكرر وسبق حله في التذكرة السابقة'])->assertOk();

        $n = $this->bell($this->submitter, 'ticket_rejected_by_admin')->sole();
        $this->assertSame('رُفضت تذكرتك', $n->title);
        $this->assertStringContainsString($t->ticket_number, $n->message);
        $this->assertStringContainsString('البلاغ مكرر وسبق حله في التذكرة السابقة', $n->message);
        $this->assertSame("/dashboard/tickets/{$t->id}", $n->action_url);
        $this->assertSame(1, $this->as($this->submitter)->getJson('/api/notifications')->json('unread_count'));

        // the page behind the link opens for the submitter and shows the same reason
        $shown = $this->as($this->submitter)->getJson("/api/v1/tickets/{$t->id}")->assertOk();
        $this->assertSame('البلاغ مكرر وسبق حله في التذكرة السابقة', $shown->json('data.rejection_reason'));
    }

    public function test_a_suggestion_rejection_says_suggestion(): void
    {
        $t = $this->ticket(['ticket_category' => 'NEW_SUGGESTION', 'title' => 'اقتراح إضافة شهادة']);

        $this->as($this->leader)->postJson("/api/v1/tickets/{$t->id}/reject", ['admin_rejection_reason' => 'خارج نطاق خطة هذا العام'])->assertOk();

        $this->assertSame('رُفض مقترحك', $this->bell($this->submitter, 'ticket_rejected_by_admin')->sole()->title);
    }

    public function test_no_rejection_notice_when_it_is_refused_repeated_self_directed_or_the_submitter_is_gone(): void
    {
        // refused: a plain member cannot reject, and a reason is mandatory
        $t = $this->ticket();
        $this->as($this->alice)->postJson("/api/v1/tickets/{$t->id}/reject", ['admin_rejection_reason' => 'سبب طويل كفاية'])->assertForbidden();
        $this->as($this->leader)->postJson("/api/v1/tickets/{$t->id}/reject", [])->assertStatus(422);
        $this->assertSame(0, PlatformNotification::where('type', 'ticket_rejected_by_admin')->count());

        // repeated: the second attempt is a conflict and nothing more is sent
        $this->as($this->leader)->postJson("/api/v1/tickets/{$t->id}/reject", ['admin_rejection_reason' => 'سبب طويل كفاية'])->assertOk();
        $this->as($this->leader)->postJson("/api/v1/tickets/{$t->id}/reject", ['admin_rejection_reason' => 'سبب طويل كفاية'])->assertStatus(409);
        $this->assertSame(1, PlatformNotification::where('type', 'ticket_rejected_by_admin')->count());

        // the rejecter is the submitter
        $own = $this->ticket(['created_by_id' => $this->leader->id, 'created_by_name' => $this->leader->name]);
        $this->as($this->leader)->postJson("/api/v1/tickets/{$own->id}/reject", ['admin_rejection_reason' => 'سبب طويل كفاية'])->assertOk();
        $this->assertCount(0, $this->bell($this->leader, 'ticket_rejected_by_admin'));

        // an inactive submitter
        $gone = $this->user('student', ['is_active' => false]);
        $x = $this->ticket(['created_by_id' => $gone->id, 'created_by_name' => $gone->name]);
        $this->as($this->leader)->postJson("/api/v1/tickets/{$x->id}/reject", ['admin_rejection_reason' => 'سبب طويل كفاية'])->assertOk();
        $this->assertCount(0, $this->bell($gone, 'ticket_rejected_by_admin'));
    }

    public function test_every_new_notice_is_in_app_only(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);
        $this->myWork($this->alice, $task, 'reject', ['reason' => 'مشغولة'])->assertOk();
        $t = $this->ticket();
        $this->as($this->leader)->postJson("/api/v1/tickets/{$t->id}/reject", ['admin_rejection_reason' => 'سبب طويل كفاية'])->assertOk();

        Queue::assertNotPushed(SendLoggedEmailJob::class);
        $this->assertSame(0, \App\Models\NotificationLog::where('channel', 'email')->count());
        $this->assertSame(0, TicketActivityLog::where('action', 'NOTIFIED')->count());
    }

    // ═══ 6. Links, and who made the assignment ═══════════════════════════════

    public function test_the_links_are_given_only_to_people_who_may_open_the_page(): void
    {
        $notifier = \App\Services\AssignmentNotifier::class;

        // nobody has the board by default: no link rather than a page that redirects them away
        $this->assertNull($notifier::managerTasksLink($this->submitter));
        $this->assertSame('/dashboard/admin/tasks/my', $notifier::myTasksLink($this->alice));

        // an explicit grant of the board gives the board link; the task list is the fallback when only that page is open to them
        $this->grantBoard($this->leader);
        $this->assertSame('/dashboard/operations/board', $notifier::managerTasksLink($this->leader->fresh()));
        $pages = \Mockery::mock(\App\Services\EffectivePageAccessService::class);
        $pages->shouldReceive('canAccess')->andReturnUsing(fn ($u, $key) => $key === 'operations.tasks');
        $this->app->instance(\App\Services\EffectivePageAccessService::class, $pages);
        $this->assertSame('/dashboard/admin/tasks', $notifier::managerTasksLink($this->admin));

        // a ticket link only for someone who may open THAT ticket
        $t = $this->ticket();
        $stranger = $this->user('student');
        $pages2 = \Mockery::mock(\App\Services\EffectivePageAccessService::class);
        $pages2->shouldReceive('canAccess')->andReturn(true);
        $this->app->instance(\App\Services\EffectivePageAccessService::class, $pages2);
        $this->assertSame("/dashboard/tickets/{$t->id}", $notifier::ticketLink($this->submitter, $t));
        $this->assertNull($notifier::ticketLink($stranger, $t), 'the page is open to them, the record is not');
        $pages3 = \Mockery::mock(\App\Services\EffectivePageAccessService::class);
        $pages3->shouldReceive('canAccess')->andReturn(false);
        $this->app->instance(\App\Services\EffectivePageAccessService::class, $pages3);
        $this->assertNull($notifier::ticketLink($this->submitter, $t), 'the record is theirs, the page is not open to them');
    }

    public function test_an_assignment_written_outside_a_request_still_tells_the_assignee_but_records_no_assigner(): void
    {
        $this->app['auth']->forgetGuards();   // nobody is signed in: a console command / a seeder / a queue job

        $task = Task::create(['title' => 'مهمة مجدولة', 'department_id' => $this->dept->id, 'assigned_to' => $this->alice->id, 'created_by' => $this->admin->id,
            'priority' => 'medium', 'status' => 'planning', 'acceptance_status' => 'pending']);

        $n = $this->bell($this->alice, 'task_assigned')->sole();
        $this->assertStringNotContainsString('أسند إليك', $n->message, 'no assigner name is invented');
        $this->assertNull(Task::find($task->id)->assigned_by_id);

        // and then nobody is told when she answers: the assigner of this round cannot be established
        $this->myWork($this->alice, $task, 'accept')->assertOk();
        $this->assertSame(0, PlatformNotification::where('type', 'task_accepted')->count());
    }

    public function test_the_assignment_round_columns_never_leave_in_an_api_response(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);

        $shown = $this->as($this->admin)->getJson("/api/admin/tasks/{$task->id}")->assertOk()->json('data');

        $this->assertArrayNotHasKey('assigned_by_id', $shown);
        $this->assertArrayNotHasKey('assigned_at', $shown);
        $this->assertArrayNotHasKey('assigned_by_id', Task::find($task->id)->toArray());
    }

    public function test_the_migration_adds_the_two_columns_and_removes_them_cleanly(): void
    {
        $migration = require base_path('database/migrations/2026_12_03_000001_add_assignment_round_to_tasks.php');

        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('tasks', 'assigned_by_id'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('tasks', 'assigned_at'));

        $migration->up();
        $migration->up(); // idempotent
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('tasks', 'assigned_by_id'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('tasks', 'assigned_at'));
    }

    // ═══ 7. Somebody else answers FOR the assignee ═══════════════════════════

    public function test_an_administrator_answering_for_the_assignee_is_named_not_the_assignee(): void
    {
        $task = $this->createTask($this->admin, ['assigned_to' => $this->alice->id]);

        $this->as($this->root)->postJson("/api/admin/tasks/{$task->id}/accept")->assertOk();
        $accepted = $this->bell($this->admin, 'task_accepted')->sole();
        $this->assertStringContainsString('المدير الأعلى', $accepted->message);
        $this->assertStringContainsString('نيابةً عن أليس', $accepted->message);

        $other = $this->createTask($this->admin, ['assigned_to' => $this->alice->id, 'title' => 'مهمة أخرى']);
        $this->as($this->root)->postJson("/api/admin/tasks/{$other->id}/reject", ['reason' => 'خارج الاختصاص'])->assertOk();
        $rejected = $this->bell($this->admin, 'task_rejected')->sole();
        $this->assertStringContainsString('سجّل المدير الأعلى اعتذار أليس', $rejected->message);
    }

    public function test_a_global_actor_answering_a_ticket_for_the_assignee_is_named(): void
    {
        $t = $this->assignedTicket($this->alice, $this->leader);

        $this->as($this->root)->postJson("/api/v1/tickets/{$t->id}/accept-task")->assertOk();

        $n = $this->bell($this->leader, 'ticket_accepted')->sole();
        $this->assertStringContainsString('نيابةً عن أليس', $n->message);
    }

    public function test_a_save_that_aborted_never_leaves_a_round_behind_for_a_later_save(): void
    {
        $task = Task::create(['title' => 'مهمة', 'department_id' => $this->dept->id, 'created_by' => $this->admin->id, 'priority' => 'medium', 'status' => 'planning', 'acceptance_status' => 'accepted']);
        $before = PlatformNotification::where('type', 'task_assigned')->count();

        // an unrelated later save of a task that already has an assignee (nothing about the assignment changes)
        $task->update(['assigned_to' => null]);
        $task->update(['title' => 'عنوان آخر']);

        $this->assertSame($before, PlatformNotification::where('type', 'task_assigned')->count());
    }
}
