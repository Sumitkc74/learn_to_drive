<?php

namespace App\Providers;

use App\Models\AppSetting;
use App\Models\GovernmentNoticeImport;
use App\Models\LearningContentImport;
use App\Models\Notice;
use App\Models\PdfExtractionRun;
use App\Models\PdfQuestionImport;
use App\Models\Question;
use App\Models\User;
use App\Observers\AdminAuditObserver;
use App\Observers\QuestionMediaReadinessObserver;
use App\Services\AdminSystemHealth;
use Illuminate\Pagination\Paginator;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The admin theme is AdminLTE 3.2 on Bootstrap 4.6, with no Tailwind
        // loaded anywhere. Laravel's default Tailwind pagination view draws
        // the prev/next arrows as <svg class="w-5 h-5">, and without
        // Tailwind those size classes do nothing, so the arrows render
        // huge on every admin list. Use the Bootstrap 4 pagination view
        // instead; it styles the same ->links() output with .pagination /
        // .page-link, which the admin CSS already provides.
        Paginator::useBootstrap();

        // Resend over HTTPS (Render free tier blocks outbound SMTP).
        // MAIL_MAILER=resend + RESEND_API_KEY in the environment.
        \Illuminate\Support\Facades\Mail::extend('resend', fn (array $config) => new \App\Mail\Transport\ResendTransport(
            $config['key'] ?? config('services.resend.key'),
            $config['endpoint'] ?? 'https://api.resend.com/emails',
            (int) ($config['timeout'] ?? 10),
        ));

        \Illuminate\Support\Facades\URL::forceRootUrl(config('app.url'));
        // Render terminates TLS in front of the app, and the APP_URL value
        // in the Render dashboard can drift back to http (live pagination
        // links were emitted as http:// despite render.yaml saying
        // https). Production is always served over https, so force that
        // scheme here instead of trusting APP_URL's scheme; other
        // environments keep the scheme from APP_URL.
        \Illuminate\Support\Facades\URL::forceScheme(app()->environment('production') ? 'https' : (parse_url(config('app.url'), PHP_URL_SCHEME) ?: 'https'));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobFailed::class, function (\Illuminate\Queue\Events\JobFailed $event) {
            app(\App\Services\Monitoring::class)->jobFailed(
                $event->job->resolveName(),
                $event->connectionName,
                $event->job->getQueue(),
                $event->exception,
            );
        });
        Queue::looping(function (Looping $event) {
            if ($event->connectionName === 'pdf-extraction') {
                app(AdminSystemHealth::class)->heartbeat();
            }
        });
        GovernmentNoticeImport::observe(\App\Observers\ContentScreeningObserver::class);
        LearningContentImport::observe(\App\Observers\ContentScreeningObserver::class);
        foreach (\App\Support\VersionedContent::TYPES as [$contentClass]) $contentClass::observe(\App\Observers\ContentVersionObserver::class);
        User::observe(AdminAuditObserver::class);
        Question::observe(AdminAuditObserver::class);
        Media::observe(QuestionMediaReadinessObserver::class);
        AppSetting::observe(AdminAuditObserver::class);
        Notice::observe(AdminAuditObserver::class);
        Notice::observe(\App\Observers\NoticeNotificationObserver::class);
        foreach ([Notice::class, \App\Models\DrivingSchool::class, \App\Models\DrivingLesson::class,
                  \App\Models\LessonBooking::class, \App\Models\LessonVehicle::class,
                  \App\Models\SchoolMembership::class, User::class, Media::class,
                  Question::class, \App\Models\TrafficSign::class, \App\Models\ExamPaper::class] as $publicClass) {
            $publicClass::observe(\App\Observers\PublicCacheObserver::class);
        }
        GovernmentNoticeImport::observe(AdminAuditObserver::class);
        LearningContentImport::observe(AdminAuditObserver::class);
        PdfQuestionImport::observe(AdminAuditObserver::class);
        PdfExtractionRun::observe(AdminAuditObserver::class);
        // Major content types get the same audit trail (incl. deletes).
        foreach ([\App\Models\TrafficSign::class, \App\Models\VisionTest::class, \App\Models\Tutorial::class,
                  \App\Models\ExamPaper::class, \App\Models\ExamInformation::class] as $contentClass) {
            $contentClass::observe(AdminAuditObserver::class);
        }
        \Illuminate\Support\Facades\View::composer('learner.layout', function ($view) {
            $view->with('learnerNotifications', \App\Support\LearnerNotifications::data());
        });
    }
}
