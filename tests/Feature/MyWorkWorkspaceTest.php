<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Support\WorkspaceScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * GET /my-work/workspace: the assignee workspace in one own-only request.
 *
 * Tasks for everybody (the very query of /my-work/tasks); tickets ONLY for a technology member, decided on the server from an
 * actual membership of an ACTIVE department whose slug is configured (never from role, text, name or leadership alone).
 */
class MyWorkWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/my-work/workspace';

    private Department $tech;

    private Department $other;

    private User $creator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tech = Department::create(['name' => 'Technology', 'name_ar' => 'إدارة التقنية', 'slug' => 'technology', 'status' => 'active', 'is_active' => true]);
        $this->other = Department::create(['name' => 'Programs', 'name_ar' => 'إدارة البرامج', 'slug' => 'programs', 'status' => 'active', 'is_active' => true]);
        $this->creator = User::factory()->create(['role' => 'operations_manager', 'is_active' => true]);
    }

    private function user(string $role = 'student', array $over = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true], $over));
    }

    private function techMember(): User
    {
        $u = $this->user();
        $this->tech->users()->attach($u->id);

        return $u;
    }

    private function task(User $to, array $over = []): Task
    {
        return Task::create(array_merge([
            'title' => 'مهمة '.Str::random(5), 'description' => 'وصف', 'department_id' => $this->other->id,
            'assigned_to' => $to->id, 'created_by' => $this->creator->id, 'priority' => 'medium',
            'status' => 'idea', 'acceptance_status' => Task::ACCEPTANCE_PENDING,
        ], $over));
    }

    private function ticket(User $to, array $over = []): Ticket
    {
        return Ticket::create(array_merge([
            'ticket_number' => 'EMC-TCK-W-'.Str::random(8),
            'title' => 'تذكرة '.Str::random(4),
            'description' => 'وصف التذكرة',
            'ticket_category' => 'OLD_ISSUE',
            'priority' => 'MEDIUM',
            'department_id' => $this->tech->id,
            'created_by_id' => $this->creator->id,
            'created_by_name' => 'مُبلِّغ',
            'status' => 'ASSIGNED',
            'assigned_to_id' => $to->id,
            'task_scope' => 'simple', 'task_points' => 30, 'estimated_hours' => 1.5,
        ], $over));
    }

    private function getAs(User $as, string $url)
    {
        // The sanctum guard caches the resolved user between requests in one test; start each call clean.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($as);

        return $this->getJson($url);
    }

    private function workspace(User $as, string $query = '')
    {
        return $this->getAs($as, self::URL.$query);
    }

    // ── authentication and gates ─────────────────────────────────────────────

    public function test_it_requires_authentication(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_a_temporary_password_must_be_replaced_first(): void
    {
        $u = $this->user('student', ['must_change_password' => true, 'password' => Hash::make('Temp-Pass-123')]);

        $this->workspace($u)->assertStatus(403)->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');
        // The sibling route answers the same, so the two stay behind the same gate.
        $this->getJson('/api/my-work/tasks')->assertStatus(403)->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');
    }

    public function test_a_scoped_api_token_is_refused_like_the_other_my_work_routes(): void
    {
        $u = $this->user();
        $token = $u->createToken('integration', ['read:courses'])->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson(self::URL)->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/my-work/tasks')->assertStatus(403);

        // A first-party login token works.
        $full = $u->createToken('api-token')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($full)->getJson(self::URL)->assertOk();
    }

    // ── technology membership (WorkspaceScope) ───────────────────────────────

    public function test_only_an_active_technology_department_membership_makes_a_tech_member(): void
    {
        $this->assertTrue(WorkspaceScope::isTechMember($this->techMember()));
    }

    public function test_every_other_way_of_looking_like_technology_is_not_membership(): void
    {
        // a member of another department
        $inOther = $this->user();
        $this->other->users()->attach($inOther->id);
        $this->assertFalse(WorkspaceScope::isTechMember($inOther));

        // a member of an inactive / archived technology department
        foreach (['inactive', 'archived'] as $status) {
            $dept = Department::create(['name' => 'T '.$status, 'name_ar' => 'ت '.$status, 'slug' => 'tech-'.$status, 'status' => $status, 'is_active' => true]);
            config(['workspace.tech_department_slugs' => ['technology', 'tech-'.$status]]);
            $u = $this->user();
            $dept->users()->attach($u->id);
            $this->assertFalse(WorkspaceScope::isTechMember($u), $status);
        }
        config(['workspace.tech_department_slugs' => ['technology']]);

        $this->tech->update(['status' => 'archived']);
        $archivedMember = $this->user();
        $this->tech->users()->attach($archivedMember->id);
        $this->assertFalse(WorkspaceScope::isTechMember($archivedMember));
        $this->tech->update(['status' => 'inactive']);
        $this->assertFalse(WorkspaceScope::isTechMember($archivedMember));
        $this->tech->update(['status' => 'active']);
        $this->assertTrue(WorkspaceScope::isTechMember($archivedMember));

        // roles without a membership
        $this->assertFalse(WorkspaceScope::isTechMember($this->user('tech_admin')));
        $this->assertFalse(WorkspaceScope::isTechMember($this->user('department_manager')));
        $this->assertFalse(WorkspaceScope::isTechMember($this->user('super_admin')));

        // the free-text users.department column
        $this->assertFalse(WorkspaceScope::isTechMember($this->user('student', ['department' => 'technology'])));
        $this->assertFalse(WorkspaceScope::isTechMember($this->user('student', ['department' => 'إدارة التقنية والدعم الفني'])));

        // a leader of the technology department who is not a member of it
        $leader = $this->user('department_manager');
        $this->tech->update(['leader_id' => $leader->id]);
        $this->assertFalse(WorkspaceScope::isTechMember($leader));
        // ... and becomes one only by actually belonging to it
        $this->tech->users()->attach($leader->id);
        $this->assertTrue(WorkspaceScope::isTechMember($leader));
    }

    public function test_the_approved_slugs_come_from_config(): void
    {
        $other = $this->user();
        $this->other->users()->attach($other->id);
        $this->assertFalse(WorkspaceScope::isTechMember($other));

        config(['workspace.tech_department_slugs' => ['programs']]);
        $this->assertTrue(WorkspaceScope::isTechMember($other));

        config(['workspace.tech_department_slugs' => []]);
        $this->assertFalse(WorkspaceScope::isTechMember($other));
        $this->assertFalse(WorkspaceScope::isTechMember($this->techMember()));
    }

    // ── the endpoint ─────────────────────────────────────────────────────────

    public function test_a_non_tech_user_gets_tasks_only_even_when_a_ticket_is_assigned_to_them(): void
    {
        $user = $this->user();
        $this->other->users()->attach($user->id);
        $task = $this->task($user);
        $this->ticket($user);

        $res = $this->workspace($user)->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.scope', 'tasks')
            ->assertJsonPath('data.includes_tickets', false)
            ->assertJsonPath('data.tickets', [])
            ->assertJsonPath('meta.tasks_total', 1)
            ->assertJsonPath('meta.tickets_total', 0)
            ->assertJsonPath('meta.truncated', false);

        $this->assertSame([$task->id], collect($res->json('data.tasks'))->pluck('id')->all());
    }

    public function test_a_user_with_no_department_at_all_gets_tasks_only(): void
    {
        $user = $this->user();
        $this->ticket($user);

        $this->workspace($user)->assertOk()
            ->assertJsonPath('data.scope', 'tasks')
            ->assertJsonPath('data.includes_tickets', false)
            ->assertJsonPath('data.tickets', [])
            ->assertJsonPath('data.tasks', []);
    }

    public function test_a_role_or_leadership_without_membership_never_gets_tickets(): void
    {
        $techAdmin = $this->user('tech_admin', ['department' => 'technology']);
        $leader = $this->user('department_manager');
        $this->tech->update(['leader_id' => $leader->id]);
        $this->ticket($techAdmin);
        $this->ticket($leader);

        foreach ([$techAdmin, $leader] as $u) {
            $this->workspace($u)->assertOk()
                ->assertJsonPath('data.scope', 'tasks')
                ->assertJsonPath('data.includes_tickets', false)
                ->assertJsonPath('data.tickets', []);
        }
    }

    public function test_a_tech_member_gets_tasks_and_tickets(): void
    {
        $user = $this->techMember();
        $pendingTask = $this->task($user);
        $doneTask = $this->task($user, ['acceptance_status' => 'accepted', 'status' => 'completed']);
        $assigned = $this->ticket($user);
        $resolved = $this->ticket($user, ['status' => 'RESOLVED', 'resolved_at' => now()]);

        $res = $this->workspace($user)->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.scope', 'tasks_and_tickets')
            ->assertJsonPath('data.includes_tickets', true)
            ->assertJsonPath('meta.tasks_total', 2)
            ->assertJsonPath('meta.tickets_total', 2)
            ->assertJsonPath('meta.truncated', false);

        $this->assertEqualsCanonicalizing([$pendingTask->id, $doneTask->id], collect($res->json('data.tasks'))->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$assigned->id, $resolved->id], collect($res->json('data.tickets'))->pluck('id')->all());

        // The ticket rows carry what the card and the accept block need: status, number and the per-ticket capabilities.
        $row = collect($res->json('data.tickets'))->firstWhere('id', $assigned->id);
        $this->assertSame('ASSIGNED', $row['status']);
        $this->assertSame($assigned->ticket_number, $row['ticket_number']);
        $this->assertTrue($row['capabilities']['accept_task']);
    }

    public function test_a_tech_member_with_one_task_and_no_tickets_still_gets_the_task(): void
    {
        $user = $this->techMember();
        $task = $this->task($user);

        $res = $this->workspace($user)->assertOk()
            ->assertJsonPath('data.scope', 'tasks_and_tickets')
            ->assertJsonPath('data.includes_tickets', true)
            ->assertJsonPath('data.tickets', [])
            ->assertJsonPath('meta.tasks_total', 1)
            ->assertJsonPath('meta.tickets_total', 0);

        $this->assertSame([$task->id], collect($res->json('data.tasks'))->pluck('id')->all());
    }

    public function test_it_is_strictly_own_only_and_ignores_every_query_parameter(): void
    {
        $me = $this->techMember();
        $them = $this->techMember();
        $myTask = $this->task($me);
        $myTicket = $this->ticket($me);
        $theirTask = $this->task($them);
        $theirTicket = $this->ticket($them);
        $unassignedTicket = $this->ticket($me, ['assigned_to_id' => null, 'status' => 'PENDING_APPROVAL']);

        $queries = [
            '',
            "?assigned_to={$them->id}", "?assigned_to_id={$them->id}", "?user_id={$them->id}", '?mine=0&all=1&scope=all',
            "?created_by={$this->creator->id}", '?department_id='.$this->other->id, '?status=RESOLVED', '?acceptance_status=accepted', '?per_page=1000&page=9',
        ];
        foreach ($queries as $q) {
            $res = $this->workspace($me, $q)->assertOk();
            $this->assertSame([$myTask->id], collect($res->json('data.tasks'))->pluck('id')->all(), $q);
            $this->assertSame([$myTicket->id], collect($res->json('data.tickets'))->pluck('id')->all(), $q);
            $this->assertNotContains($theirTask->id, collect($res->json('data.tasks'))->pluck('id')->all());
            $this->assertNotContains($theirTicket->id, collect($res->json('data.tickets'))->pluck('id')->all());
            $this->assertNotContains($unassignedTicket->id, collect($res->json('data.tickets'))->pluck('id')->all());
        }

        $res = $this->workspace($them)->assertOk();
        $this->assertSame([$theirTask->id], collect($res->json('data.tasks'))->pluck('id')->all());
        $this->assertSame([$theirTicket->id], collect($res->json('data.tickets'))->pluck('id')->all());
    }

    public function test_a_collective_task_parent_is_left_out_like_in_my_work_tasks(): void
    {
        $me = $this->user();
        $parent = $this->task($me);
        $this->task($me, ['parent_task_id' => $parent->id]);

        $this->assertCount(1, $this->workspace($me)->assertOk()->json('data.tasks'));
    }

    public function test_the_tasks_are_identical_to_my_work_tasks_for_the_same_user(): void
    {
        foreach ([$this->user(), $this->techMember()] as $user) {
            $this->task($user);
            $this->task($user, ['acceptance_status' => 'accepted', 'status' => 'in_progress']);
            $this->task($user, ['acceptance_status' => 'rejected']);
            $this->task($user, ['acceptance_status' => 'accepted', 'status' => 'completed']);
            DB::table('tasks')->where('assigned_to', $user->id)->orderBy('id')->limit(1)->update(['updated_at' => now()->subDays(3)]);

            $workspace = $this->workspace($user)->assertOk();
            $tasks = $this->getAs($user, '/api/my-work/tasks')->assertOk();

            // Same rows, same order, same resource shape; the meta total and cap flag match too.
            $this->assertSame($tasks->json('data'), $workspace->json('data.tasks'));
            $this->assertSame($tasks->json('meta.total'), $workspace->json('meta.tasks_total'));
            $this->assertSame($tasks->json('meta.truncated'), $workspace->json('meta.truncated'));
            $this->assertCount(4, $workspace->json('data.tasks'));
        }
    }

    public function test_the_ticket_rows_are_the_rows_of_the_ticket_list(): void
    {
        $user = $this->techMember();
        $this->ticket($user);
        $this->ticket($user, ['status' => 'IN_PROGRESS', 'accepted_at' => now()]);
        $this->ticket($user, ['status' => 'REJECTED_BY_ASSIGNEE']);

        $workspace = $this->workspace($user)->assertOk()->json('data.tickets');
        $list = $this->getAs($user, '/api/v1/tickets?assigned_to_id='.$user->id.'&per_page=50')->assertOk()->json('data.data');

        $this->assertCount(3, $workspace);
        $this->assertSame($list, $workspace);
    }

    public function test_the_caps_come_from_config_and_each_list_says_whether_it_was_cut(): void
    {
        config(['workspace.max_tasks' => 2, 'workspace.max_tickets' => 2]);
        $me = $this->techMember();

        // Neither cut: exactly at the caps.
        $this->task($me);
        $this->task($me);
        $this->ticket($me);
        $this->ticket($me);
        $this->workspace($me)->assertOk()
            ->assertJsonCount(2, 'data.tasks')->assertJsonCount(2, 'data.tickets')
            ->assertJsonPath('meta.tasks_total', 2)->assertJsonPath('meta.tickets_total', 2)
            ->assertJsonPath('meta.truncated', false)
            ->assertJsonPath('meta.tasks_truncated', false)
            ->assertJsonPath('meta.tickets_truncated', false);

        // Tasks only cut: the totals stay the real ones.
        $this->task($me);
        $this->workspace($me)->assertOk()
            ->assertJsonCount(2, 'data.tasks')->assertJsonCount(2, 'data.tickets')
            ->assertJsonPath('meta.tasks_total', 3)->assertJsonPath('meta.tickets_total', 2)
            ->assertJsonPath('meta.truncated', true)
            ->assertJsonPath('meta.tasks_truncated', true)
            ->assertJsonPath('meta.tickets_truncated', false);

        // Both cut.
        $this->ticket($me);
        $this->workspace($me)->assertOk()
            ->assertJsonCount(2, 'data.tasks')->assertJsonCount(2, 'data.tickets')
            ->assertJsonPath('meta.tasks_total', 3)->assertJsonPath('meta.tickets_total', 3)
            ->assertJsonPath('meta.truncated', true)
            ->assertJsonPath('meta.tasks_truncated', true)
            ->assertJsonPath('meta.tickets_truncated', true);

        // Tickets only cut (a second member with one task and three tickets).
        $other = $this->techMember();
        $this->task($other);
        $this->ticket($other);
        $this->ticket($other);
        $this->ticket($other);
        $this->workspace($other)->assertOk()
            ->assertJsonCount(1, 'data.tasks')->assertJsonCount(2, 'data.tickets')
            ->assertJsonPath('meta.tasks_total', 1)->assertJsonPath('meta.tickets_total', 3)
            ->assertJsonPath('meta.truncated', true)
            ->assertJsonPath('meta.tasks_truncated', false)
            ->assertJsonPath('meta.tickets_truncated', true);
    }

    public function test_the_workspace_cap_never_changes_my_work_tasks(): void
    {
        config(['workspace.max_tasks' => 1, 'workspace.max_tickets' => 1]);
        $me = $this->user();
        $this->task($me);
        $this->task($me);

        $this->workspace($me)->assertOk()->assertJsonCount(1, 'data.tasks')->assertJsonPath('meta.tasks_truncated', true);
        $this->getAs($me, '/api/my-work/tasks')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.truncated', false);
    }

    public function test_a_non_tech_user_reports_no_ticket_truncation(): void
    {
        config(['workspace.max_tickets' => 1]);
        $me = $this->user();
        $this->ticket($me);
        $this->ticket($me);

        $this->workspace($me)->assertOk()
            ->assertJsonPath('meta.tickets_total', 0)
            ->assertJsonPath('meta.truncated', false)
            ->assertJsonPath('meta.tasks_truncated', false)
            ->assertJsonPath('meta.tickets_truncated', false);
    }

    public function test_configured_slugs_are_matched_in_lowercase_whatever_the_case_or_spacing(): void
    {
        $member = $this->techMember();

        // A value set at runtime (a test, tinker) is normalised by WorkspaceScope itself.
        config(['workspace.tech_department_slugs' => [' Technology ', 'OTHER-DEPT']]);
        $this->assertTrue(WorkspaceScope::isTechMember($member));
        config(['workspace.tech_department_slugs' => ['  ', '']]);
        $this->assertFalse(WorkspaceScope::isTechMember($member));

        // The environment value is normalised by the config file: mixed case, spaces, empty items and duplicates.
        $key = 'WORKSPACE_TECH_DEPARTMENT_SLUGS';
        $serverBefore = $_SERVER[$key] ?? null;
        $envBefore = $_ENV[$key] ?? null;
        $_SERVER[$key] = $_ENV[$key] = ' Technology , TECH-Support ,, technology ';
        try {
            $loaded = require config_path('workspace.php');
        } finally {
            $serverBefore === null ? ($_SERVER[$key] = null) : ($_SERVER[$key] = $serverBefore);
            $envBefore === null ? ($_ENV[$key] = null) : ($_ENV[$key] = $envBefore);
            if ($serverBefore === null) {
                unset($_SERVER[$key]);
            }
            if ($envBefore === null) {
                unset($_ENV[$key]);
            }
        }
        $this->assertSame(['technology', 'tech-support'], $loaded['tech_department_slugs']);
    }

    public function test_a_ticket_created_by_the_caller_but_assigned_to_someone_else_never_appears(): void
    {
        $me = $this->techMember();
        $colleague = $this->techMember();
        $mine = $this->ticket($me);
        $createdByMe = $this->ticket($colleague, ['created_by_id' => $me->id, 'created_by_name' => $me->name]);

        $ids = collect($this->workspace($me)->assertOk()->json('data.tickets'))->pluck('id')->all();
        $this->assertSame([$mine->id], $ids);
        $this->assertNotContains($createdByMe->id, $ids);

        // The colleague, who holds it, sees it.
        $this->assertSame([$createdByMe->id], collect($this->workspace($colleague)->assertOk()->json('data.tickets'))->pluck('id')->all());
    }

    public function test_the_ticket_path_runs_the_same_number_of_queries_for_3_and_for_30_tickets(): void
    {
        $few = $this->techMember();
        $many = $this->techMember();
        foreach (range(1, 3) as $i) {
            $this->ticket($few);
        }
        foreach (range(1, 30) as $i) {
            $this->ticket($many);
        }

        $count = function (User $u): int {
            $this->workspace($u)->assertOk(); // warm: the first request of a process may boot one-off lookups
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $res = $this->workspace($u)->assertOk();

            return $n * 1000 + count($res->json('data.tickets'));
        };

        $a = $count($few);
        $b = $count($many);
        $this->assertSame(3, $a % 1000);
        $this->assertSame(30, $b % 1000);
        $this->assertSame(intdiv($a, 1000), intdiv($b, 1000), 'the ticket path must not query per ticket');
    }
}
