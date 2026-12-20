<?php

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;

/*
 * Rumahweb disables `proc_open`: a scheduled job that starts a new process fails
 * on every run (2026-11-09 to 2026-12-04, unnoticed). Every job must run inside
 * `schedule:run`, name a real command, and a closure command must only ask for
 * classes that exist. Boots the app without a database; runs in CI.
 */
uses(LaravelTestCase::class);

it('runs every scheduled job in-process, with a command that can be built', function () {
    $kernel = app(Kernel::class);
    $kernel->bootstrap();
    $commands = $kernel->all();

    $jobs = [];
    foreach (app(Schedule::class)->events() as $event) {
        expect($event)->toBeInstanceOf(CallbackEvent::class);
        $jobs[$event->description] = $event->expression;
    }
    ksort($jobs);

    expect($jobs)->toBe([
        'account:kunci-pin-lemah' => '30 1 * * *',
        'bd:agenda-reminder' => '*/5 * * * *',
        'bd:mulai-task-berulang' => '0 * * * *',
        'event:selesai-otomatis' => '*/5 * * * *',
        'hris:dw-kehadiran' => '*/5 * * * *',
        'hris:enkripsi-data-pribadi' => '50 1 * * *',
        'hris:harian' => '10 1 * * *',
        'hris:pengingat-absen' => '*/5 * * * *',
        'konten:google-sync' => '0 */3 * * *',
        'marketing:jaga-berkas' => '0 2 * * *',
    ]);

    foreach (array_keys($jobs) as $name) {
        expect($commands)->toHaveKey($name);
        if ($commands[$name] instanceof ClosureCommand) {
            $closure = (new ReflectionProperty(ClosureCommand::class, 'callback'))->getValue($commands[$name]);
            foreach ((new ReflectionFunction($closure))->getParameters() as $parameter) {
                expect(class_exists($parameter->getType()->getName()))->toBeTrue();
            }
        }
    }
});
