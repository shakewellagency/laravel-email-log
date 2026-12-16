<?php

namespace Shakewell\EmailLog;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Shakewell\EmailLog\Http\SesEventController;
use Shakewell\EmailLog\Listeners\LogSentEmail;

class EmailLogServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/email-log.php', 'email-log');
        $this->app->singleton(LogSentEmail::class);
    }

    public function boot(): void
    {
        Event::listen(MessageSending::class, [LogSentEmail::class, 'sending']);
        Event::listen(MessageSent::class, LogSentEmail::class);
        // Settle sends the transport refused: with the error when a queued job throws, without it otherwise.
        Event::listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $event) => $this->app->make(LogSentEmail::class)->failed($event->exception));
        Event::listen(JobProcessed::class, fn () => $this->app->make(LogSentEmail::class)->failed());
        $this->app->terminating(fn () => $this->app->make(LogSentEmail::class)->failed());

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->publishes([
            __DIR__.'/../config/email-log.php' => config_path('email-log.php'),
        ], 'email-log-config');

        $this->bootSesEvents();
    }

    private function bootSesEvents(): void
    {
        $configurationSet = config('email-log.ses_events.configuration_set');
        if ($configurationSet && ! config('services.ses.options.ConfigurationSetName')) {
            config(['services.ses.options.ConfigurationSetName' => $configurationSet]);
        }

        // No middleware group: SNS sends no session or CSRF token. The controller checks the topic and signature.
        if (config('email-log.ses_events.topic_arn') && ! $this->app->routesAreCached()) {
            Route::post(config('email-log.ses_events.path'), SesEventController::class)
                ->middleware('throttle:'.config('email-log.ses_events.throttle'))
                ->name('email-log.ses-events');
        }
    }
}
