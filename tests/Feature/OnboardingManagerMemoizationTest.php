<?php

declare(strict_types = 1);

namespace Wallacemartinss\FilamentOnboarding\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Wallacemartinss\FilamentOnboarding\Enums\{CompletionMode, StepType};
use Wallacemartinss\FilamentOnboarding\Facades\Onboarding;
use Wallacemartinss\FilamentOnboarding\Models\{OnboardingFlow, OnboardingStep};
use Wallacemartinss\FilamentOnboarding\Tests\Fixtures\Subject;
use Wallacemartinss\FilamentOnboarding\Tests\TestCase;

/**
 * The launcher asks `Onboarding::current()` in the layout of every page; a
 * widget, a page, or an action asks again elsewhere on the same request —
 * each building its own SubjectOnboarding. That instance stayed cheap, but
 * its progress queries were not: every one of those callers used to run its
 * own `onboarding_step_progress`/`onboarding_flow_progress` read, on every
 * page that carries more than one onboarding surface.
 *
 * The fix caches the *progress rows*, not the instance — a SubjectOnboarding
 * still re-syncs its condition-backed steps on every fresh ask (a Note
 * created mid-request must still complete its step immediately; see
 * ConditionBuilderTest), it just no longer pays to re-read progress that
 * another instance already loaded this request.
 */
class OnboardingManagerMemoizationTest extends TestCase
{
    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subject = Subject::create(['name' => 'Ada']);

        $flow = OnboardingFlow::create([
            'key'       => 'journey',
            'title'     => ['en' => 'Get started'],
            'is_active' => true,
        ]);

        OnboardingStep::create([
            'flow_id'         => $flow->id,
            'key'             => 'first',
            'type'            => StepType::Task,
            'title'           => ['en' => 'First'],
            'completion_mode' => CompletionMode::Manual,
            'is_required'     => false,
        ]);
    }

    /**
     * The second ask must not repeat the queries the first one already paid
     * for — that repetition, doubled on every page carrying the launcher plus
     * a widget or a page, is the whole bug.
     */
    public function test_the_second_ask_does_not_repeat_the_progress_queries(): void
    {
        Onboarding::for($this->subject)->flow('journey');

        DB::connection()->enableQueryLog();

        // A brand new SubjectOnboarding — same subject, same scope.
        Onboarding::for($this->subject)->flow('journey');

        // Flow *definitions* are re-queried on purpose (caching them is a
        // separate, already-tested concern — see CacheTest). What must not
        // repeat is the *progress* read: that duplication is this bug.
        $progressQueries = collect(DB::connection()->getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'onboarding_step_progress')
                || str_contains($query['query'], 'onboarding_flow_progress'));

        $this->assertCount(0, $progressQueries);

        DB::connection()->disableQueryLog();
    }

    /**
     * A tick recorded through one instance is visible to the next without a
     * fresh query — they no longer share identity, but they share the same
     * underlying Collection.
     */
    public function test_a_tick_through_one_instance_is_visible_to_the_next_without_a_query(): void
    {
        Onboarding::for($this->subject)->complete('first');

        DB::connection()->enableQueryLog();

        $isCompleted = Onboarding::for($this->subject)->flow('journey')->step('first')->isCompleted();

        $progressQueries = collect(DB::connection()->getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'onboarding_step_progress'));

        $this->assertTrue($isCompleted);
        $this->assertCount(0, $progressQueries);

        DB::connection()->disableQueryLog();
    }

    /**
     * A different scope is a different subject's journey, entirely — it must
     * not share the cache slot (and, in a real app, not the progress rows).
     */
    public function test_a_different_scope_does_not_share_the_cached_progress(): void
    {
        $tenantA = Subject::create(['name' => 'Acme']);
        $tenantB = Subject::create(['name' => 'Globex']);

        Onboarding::for($this->subject, $tenantA)->complete('first');

        $this->assertFalse(
            Onboarding::for($this->subject, $tenantB)->flow('journey')->step('first')->isCompleted()
        );
    }

    /**
     * Resetting a flow must not leave a stale, already-completed progress
     * collection cached for the next instance that asks.
     */
    public function test_reset_is_visible_to_the_next_instance(): void
    {
        Onboarding::for($this->subject)->complete('first');

        Onboarding::for($this->subject)->reset('journey');

        $this->assertFalse(
            Onboarding::for($this->subject)->flow('journey')->step('first')->isCompleted()
        );
    }
}
