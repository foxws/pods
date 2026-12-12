<?php

declare(strict_types=1);

use Domain\Shared\Enums\Logging;
use Foundation\Settings\GeneralSettings;
use Illuminate\Support\Facades\Log;
use Integrations\Lpod\Exceptions\LpodException;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Support\Logging\FollowLoggingSetting;

/**
 * Makes the default channel one that follows the Logging setting, as the stderr channel does in production,
 * and returns what it writes.
 */
function journal(): TestHandler
{
    config([
        'logging.default' => 'journal',
        'logging.channels.journal' => [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
            'tap' => [FollowLoggingSetting::class],
        ],
    ]);

    $follower = Log::channel('journal')->getLogger()->getHandlers()[0];

    return (fn (): TestHandler => $this->handler)->call($follower);
}

function chooseLogging(Logging $logging): void
{
    $settings = app(GeneralSettings::class);
    $settings->logging = $logging->value;
    $settings->save();
}

/**
 * @return list<string>
 */
function journalLevels(TestHandler $journal): array
{
    return array_map(fn (LogRecord $record): string => $record->level->getName(), $journal->getRecords());
}

it('starts with errors and host problems', function () {
    expect(Logging::current())->toBe(Logging::Problems);
});

it('writes only the entries at or above the chosen level', function (Logging $logging, array $levels) {
    $journal = journal();
    chooseLogging($logging);

    Log::debug('A mail sent through the log mailer.');
    Log::info('Something routine.');
    Log::warning('Something odd.');
    Log::error('Something broke.');

    expect(journalLevels($journal))->toBe($levels);
})->with([
    'errors' => [Logging::Errors, ['ERROR']],
    'problems' => [Logging::Problems, ['WARNING', 'ERROR']],
    'everything' => [Logging::Everything, ['DEBUG', 'INFO', 'WARNING', 'ERROR']],
]);

it('follows a change without a new channel, as a worker keeps its channels', function () {
    $journal = journal();
    chooseLogging(Logging::Errors);

    Log::warning('Left out.');

    chooseLogging(Logging::Everything);
    app()->forgetScopedInstances();

    Log::warning('Written.');

    expect($journal->getRecords())->toHaveCount(1)
        ->and($journal->getRecords()[0]->message)->toBe('Written.');
});

it('leaves host errors out when only errors in Pods are logged', function () {
    $journal = journal();
    chooseLogging(Logging::Errors);

    report(new LpodException('Could not connect to me@example.test: timed out'));

    expect($journal->getRecords())->toBeEmpty();
});

it('logs a host error as one line, once every 10 minutes per message', function () {
    $journal = journal();
    chooseLogging(Logging::Problems);

    report(new LpodException('Could not connect to me@example.test: timed out'));
    report(new LpodException('Could not connect to me@example.test: timed out'));
    report(new LpodException('lpod: no such application: hello'));

    expect($journal->getRecords())->toHaveCount(2)
        ->and($journal->getRecords()[0]->level)->toBe(Level::Warning)
        ->and($journal->getRecords()[0]->message)->toBe('Could not connect to me@example.test: timed out')
        ->and($journal->getRecords()[0]->context)->toBe([]);

    $this->travel(11)->minutes();

    report(new LpodException('Could not connect to me@example.test: timed out'));

    expect($journal->getRecords())->toHaveCount(3);
});

it('logs every host error with its exception when everything is logged', function () {
    $journal = journal();
    chooseLogging(Logging::Everything);

    report($exception = new LpodException('Could not connect to me@example.test: timed out'));
    report(new LpodException('Could not connect to me@example.test: timed out'));

    expect($journal->getRecords())->toHaveCount(2)
        ->and($journal->getRecords()[0]->level)->toBe(Level::Error)
        ->and($journal->getRecords()[0]->context['exception'])->toBe($exception);
});

it('still logs errors in Pods itself whatever is chosen', function () {
    $journal = journal();
    chooseLogging(Logging::Errors);

    report(new RuntimeException('A bug.'));

    expect(journalLevels($journal))->toBe(['ERROR']);
});
