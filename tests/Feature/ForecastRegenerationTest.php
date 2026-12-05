<?php

use App\Domain\Reporting\Models\ItemForecast;
use App\Domain\Reporting\Services\ItemForecastService;
use App\Filament\Widgets\Reorder;
use App\Jobs\RegenerateItemForecasts;
use App\Livewire\ForecastProgress;
use App\Models\User;
use App\Support\Stats\ForecastRegeneration;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::create([
        'name' => 'Tester',
        'email' => 'tester@example.test',
        'password' => bcrypt('secret'),
    ]));
});

describe('regeneration tracker', function () {
    it('is idle by default', function () {
        expect(ForecastRegeneration::isRunning())->toBeFalse()
            ->and(ForecastRegeneration::percentage())->toBeNull();
    });

    it('reports no percentage while waiting for a worker', function () {
        ForecastRegeneration::queue();

        expect(ForecastRegeneration::isRunning())->toBeTrue()
            ->and(ForecastRegeneration::percentage())->toBeNull();
    });

    it('tracks progress and clamps at the total', function () {
        ForecastRegeneration::start(4);
        ForecastRegeneration::advance();

        expect(ForecastRegeneration::percentage())->toBe(25);

        ForecastRegeneration::advance(10);

        expect(ForecastRegeneration::current())->toBe(['processed' => 4, 'total' => 4]);
    });

    it('ignores advances when no run is active', function () {
        ForecastRegeneration::advance();

        expect(ForecastRegeneration::isRunning())->toBeFalse();
    });
});

describe('forecast generation', function () {
    it('reports every material and clears the run when done', function () {
        foreach (['Material A', 'Material B', 'Material C'] as $name) {
            materialNamed($name);
        }
        $seen = [];

        app(ItemForecastService::class)->generate(afterEach: function (int $itemId) use (&$seen) {
            $seen[] = $itemId;
        });

        expect($seen)->toHaveCount(3);

        ForecastRegeneration::queue();
        app()->call([new RegenerateItemForecasts, 'handle']);

        expect(ForecastRegeneration::isRunning())->toBeFalse()
            ->and(ItemForecast::count())->toBe(3);
    });

    it('clears the run when the job fails', function () {
        ForecastRegeneration::queue();

        (new RegenerateItemForecasts)->failed(new RuntimeException('worker died'));

        expect(ForecastRegeneration::isRunning())->toBeFalse();
    });
});

describe('reorder widget', function () {
    it('queues a regeneration from the header button', function () {
        Queue::fake();

        Livewire::test(Reorder::class)
            ->assertActionVisible(TestAction::make('regenerateStats')->table())
            ->callAction(TestAction::make('regenerateStats')->table());

        Queue::assertPushed(RegenerateItemForecasts::class);
        expect(ForecastRegeneration::isRunning())->toBeTrue();
    });

    it('swaps the button for the progress bar in the same request as the click', function () {
        Queue::fake();

        Livewire::test(Reorder::class)
            ->assertDontSeeLivewire(ForecastProgress::class)
            ->callAction(TestAction::make('regenerateStats')->table())
            ->assertSeeLivewire(ForecastProgress::class)
            ->assertDontSee('Neu berechnen');
    });

    it('does not queue a second run while one is in progress', function () {
        Queue::fake();
        ForecastRegeneration::start(10);

        Livewire::test(Reorder::class)
            ->callAction(TestAction::make('regenerateStats')->table());

        Queue::assertNothingPushed();
    });

    it('shows the progress bar instead of the button while running', function () {
        ForecastRegeneration::start(8);
        ForecastRegeneration::advance(2);

        Livewire::test(Reorder::class)
            ->assertSeeLivewire(ForecastProgress::class)
            ->assertDontSee('Neu berechnen');
    });

    it('shows the button when idle', function () {
        Livewire::test(Reorder::class)
            ->assertDontSeeLivewire(ForecastProgress::class)
            ->assertSee('Neu berechnen');
    });
});

describe('progress bar', function () {
    it('renders the current progress', function () {
        ForecastRegeneration::start(8);
        ForecastRegeneration::advance(2);

        Livewire::test(ForecastProgress::class)
            ->assertSee('Berechne 2 / 8')
            ->assertSee('25 %')
            ->assertDontSeeText('Wartet auf Worker');
    });

    it('shows a waiting state before a worker picks the run up', function () {
        ForecastRegeneration::queue();

        Livewire::test(ForecastProgress::class)
            ->assertSee('Wartet auf Worker');
    });

    it('notifies and refreshes the table once the run finishes', function () {
        ForecastRegeneration::start(8);

        $progress = Livewire::test(ForecastProgress::class)
            ->assertNotDispatched(ForecastProgress::FINISHED_EVENT);

        ForecastRegeneration::finish();

        $progress->call('refreshProgress')
            ->assertSet('running', false)
            ->assertDispatched(ForecastProgress::FINISHED_EVENT)
            ->assertNotified('Lagerprognose neu berechnet');
    });
});
