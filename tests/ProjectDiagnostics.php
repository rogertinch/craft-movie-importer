<?php

namespace tinch\movieimporter\tests;

use PHPUnit\Event\Event;
use PHPUnit\Event\Test\DeprecationTriggered;
use PHPUnit\Event\Test\PhpDeprecationTriggered;
use PHPUnit\Event\Tracer\Tracer;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

// Pest 3 checks failOnWarning but does not use PHPUnit's failOnDeprecation
// when computing its exit code. Keep vendor reports visible and fail on ours.
final class ProjectDiagnostics implements Extension, Tracer
{
    /** @var array<string, string> */
    private array $issues = [];

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerTracer($this);
        register_shutdown_function(function () {
            if ($this->issues) {
                foreach ($this->issues as $location => $message) {
                    fwrite(STDERR, "Project deprecation at $location: $message\n");
                }
                exit(1);
            }
        });
    }

    public function trace(Event $event): void
    {
        if (!$event instanceof DeprecationTriggered && !$event instanceof PhpDeprecationTriggered) {
            return;
        }
        $file = $event->file();
        $root = dirname(__DIR__);
        foreach (['src', 'tests'] as $folder) {
            if (str_starts_with($file, $root . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR)) {
                $this->issues[$file . ':' . $event->line()] = $event->message();
            }
        }
    }
}
