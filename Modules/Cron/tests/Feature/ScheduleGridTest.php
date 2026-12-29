<?php

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Column\Models\Column;
use Modules\Cron\Models\Cron;
use Modules\Cron\Models\CronSchedule;

require_once __DIR__.'/../../../Storefront/tests/Helpers.php';

/*
| The run history only has rows where the scheduler runs, and both screens failed as soon as one
| existed. "select-item" alone proves nothing here: the filter and delete partials print it too.
*/

beforeEach(function () {
    $this->cron = Cron::query()->forceCreate([
        'title' => 'Queue worker', 'description' => 'Runs the queue', 'command' => 'test:schedule-grid', 'cron_expression' => '* * * * *', 'status' => 1,
    ]);
    $this->run = CronSchedule::query()->forceCreate([
        'cron_id' => $this->cron->id, 'title' => 'Queue worker has run', 'command' => $this->cron->command,
        'status' => config('cron.cron_schedule_status_success'), 'execute_date' => now(), 'finished_date' => now(),
    ]);

    // The list reads its columns from the menu entry that links to it.
    $menuId = DB::table('menu')->insertGetId(['label' => 'Cron Schedule List', 'link' => 'admin.schedule.index', 'status' => 1]);
    foreach (['id', 'title', 'command', 'message', 'execute_date', 'finished_date', 'status', 'created_at'] as $order => $code) {
        Column::query()->create(['name' => $code, 'code' => $code, 'sort_order' => $order, 'is_default' => 1, 'menu_id' => $menuId, 'is_sortable' => 1]);
    }
});

/**
 * The run history table of a page or of a grid refresh: header count, cell count of the only row
 * and the ids of its row checkboxes.
 *
 * @return array{headers: int, cells: int, checkboxes: list<string>}
 */
function scheduleGrid(TestResponse $response): array
{
    $document = new DOMDocument;
    @$document->loadHTML($response->baseResponse instanceof JsonResponse ? $response->json('content.html') : $response->getContent());
    $xpath = new DOMXPath($document);

    return [
        'headers' => $xpath->query('//tr[@class="data-heading"]/th')->length,
        'cells' => $xpath->query('//tr[@class="data-heading"]/ancestor::table/tbody/tr/td')->length,
        'checkboxes' => array_map(
            fn (DOMElement $input): string => $input->getAttribute('data-id'),
            iterator_to_array($xpath->query('//tbody//input[contains(@class, "select-item")]'), false),
        ),
    ];
}

dataset('history screens', [
    'schedule list' => ['get', 'admin.schedule.index', false],
    'schedule list refresh' => ['post', 'admin.schedule.filters', false],
    'cron edit page' => ['get', 'admin.cron.edit', true],
    'cron edit page refresh' => ['post', 'admin.cron_schedule.filters', true],
]);

test('the run history lists a run with its checkbox', function (string $method, string $route, bool $ofOneCron) {
    $this->actingAs(storefrontAdmin([$route, 'admin.schedule.mass_delete', 'admin.schedule.delete', 'admin.cron_schedule.delete']));

    $response = $this->{$method}(route($route, updateUrlParams($ofOneCron ? [$this->cron->id] : [])))
        ->assertSuccessful()
        ->assertSee('Queue worker has run');

    expect(scheduleGrid($response))->toBe(['headers' => 10, 'cells' => 10, 'checkboxes' => [(string) $this->run->id]]);
})->with('history screens');

test('the run history has no checkbox column without the bulk delete permission', function (string $method, string $route, bool $ofOneCron) {
    $this->actingAs(storefrontAdmin([$route]));

    $response = $this->{$method}(route($route, updateUrlParams($ofOneCron ? [$this->cron->id] : [])))
        ->assertSuccessful()
        ->assertSee('Queue worker has run');

    expect(scheduleGrid($response))->toBe(['headers' => 9, 'cells' => 9, 'checkboxes' => []]);
})->with('history screens');

test('the run history shows no finished date for a run that is still pending', function (string $method, string $route, bool $ofOneCron) {
    $this->actingAs(storefrontAdmin([$route]));
    $this->run->forceFill([
        'status' => config('cron.cron_schedule_status_pending'), 'execute_date' => '2026-01-15 12:00:00', 'finished_date' => null,
    ])->save();

    $response = $this->{$method}(route($route, updateUrlParams($ofOneCron ? [$this->cron->id] : [])))->assertSuccessful();

    $document = new DOMDocument;
    @$document->loadHTML($response->baseResponse instanceof JsonResponse ? $response->json('content.html') : $response->getContent());
    $xpath = new DOMXPath($document);
    $cell = fn (string $column): string => trim($xpath->evaluate(
        'string(//tr[@class="data-heading"]/ancestor::table/tbody/tr/td[count(//th[@data-field="'.$column.'"]/preceding-sibling::th) + 1])'
    ));

    expect($cell('execute_date'))->toContain('15 Jan 2026')
        ->and($cell('finished_date'))->toBe('-');
})->with('history screens');
