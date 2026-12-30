<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Learner\{LibraryController,AuthController,PracticeController,SupportController};
Route::get('/', [LibraryController::class,'home'])->name('learn.home');
Route::get('sitemap.xml', function () {
    $urls = ['/', '/learn/schools', '/learn/driving-lessons', '/learn/practice', '/learn/library',
        '/learn/library/traffic-sign', '/learn/library/question-bank', '/learn/library/exam-information',
        '/learn/library/tutorial', '/learn/library/vision-test', '/learn/library/notice',
        '/learn/sign-flashcards', '/learn/licence-journey', '/learn/trial-prep', '/learn/premium', '/learn/private-lessons', '/learn/demo',
        '/learn/privacy', '/learn/terms', '/learn/cookies', '/learn/data-deletion', '/learn/changelog'];
    foreach (\App\Models\DrivingSchool::publicListing()->where('status', 'Approved')->pluck('id') as $id) {
        $urls[] = '/learn/schools/'.$id;
    }
    $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
    foreach ($urls as $url) {
        $xml .= '<url><loc>'.e(url($url)).'</loc></url>';
    }
    return response($xml.'</urlset>', 200, ['Content-Type' => 'application/xml']);
})->name('sitemap');
Route::prefix('learn')->name('learn.')->group(function () {
    Route::get('driving-lessons', [\App\Http\Controllers\Learner\DrivingLessonController::class, 'index'])->name('lessons');
    Route::get('schools', [\App\Http\Controllers\Learner\SchoolMapController::class, 'index'])->name('schools');
    Route::get('schools-compare', [\App\Http\Controllers\Learner\SchoolMapController::class, 'compare'])->name('schools.compare');
    Route::get('schools/{school}', [\App\Http\Controllers\Learner\SchoolMapController::class, 'show'])->whereNumber('school')->name('schools.show');
    Route::post('language', [\App\Http\Controllers\Learner\LanguageController::class, 'update'])->name('language');
    Route::get('premium',[\App\Http\Controllers\Learner\PremiumController::class,'index'])->name('premium');
    Route::view('terms','learner.terms')->name('terms');
    Route::view('privacy','learner.privacy')->name('privacy');
    Route::get('data-deletion',[\App\Http\Controllers\Learner\DataDeletionController::class,'form'])->name('data-deletion');
    Route::post('data-deletion',[\App\Http\Controllers\Learner\DataDeletionController::class,'store'])->middleware('throttle:3,60,data-deletion')->name('data-deletion.store');
    Route::view('cookies','learner.cookies')->name('cookies');
    Route::get('auth/google',[\App\Http\Controllers\Learner\GoogleLoginController::class,'redirect'])->middleware('throttle:10,1,google')->name('google');
    Route::get('auth/google/callback',[\App\Http\Controllers\Learner\GoogleLoginController::class,'callback'])->middleware('throttle:10,1,google')->name('google.callback');
    Route::get('auth/google/finish',[\App\Http\Controllers\Learner\GoogleLoginController::class,'finishForm'])->name('google.finish');
    Route::post('auth/google/finish',[\App\Http\Controllers\Learner\GoogleLoginController::class,'finish'])->middleware('throttle:5,1,google-signup')->name('google.finish.submit');
    Route::get('forgot-password',[\App\Http\Controllers\Learner\EmailSecurityController::class,'forgot'])->name('password.request');
    Route::post('forgot-password',[\App\Http\Controllers\Learner\EmailSecurityController::class,'email'])->middleware('throttle:3,1,learner-recovery')->name('password.email');
    Route::get('reset-password/{token}',[\App\Http\Controllers\Learner\EmailSecurityController::class,'resetForm'])->name('password.reset');
    Route::post('reset-password',[\App\Http\Controllers\Learner\EmailSecurityController::class,'reset'])->middleware('throttle:5,1,learner-reset')->name('password.update');
    Route::view('demo','learner.demo')->name('demo');
    Route::view('changelog','learner.changelog')->name('changelog');
    Route::post('demo-login/student',[\App\Http\Controllers\Learner\DemoLoginController::class,'student'])->middleware('throttle:10,1')->name('demo-login.student');
    Route::post('demo-login/admin',[\App\Http\Controllers\Learner\DemoLoginController::class,'admin'])->middleware('throttle:10,1')->name('demo-login.admin');
    Route::post('demo-login/{role}',[\App\Http\Controllers\Learner\DemoLoginController::class,'role'])->whereIn('role',['learner','premium','owner','instructor','admin'])->middleware('throttle:20,1')->name('demo-login.role');
    Route::post('demo/switch/{role}',[\App\Http\Controllers\Learner\DemoLoginController::class,'switchRole'])->whereIn('role',['learner','premium','owner','instructor','admin'])->middleware('throttle:20,1')->name('demo.switch');
    Route::post('demo/reset',[\App\Http\Controllers\Learner\DemoLoginController::class,'reset'])->middleware('throttle:10,1')->name('demo.reset');
    Route::post('demo/exit',[\App\Http\Controllers\Learner\DemoLoginController::class,'exit'])->middleware('throttle:10,1')->name('demo.exit');
    Route::get('offline',[\App\Http\Controllers\Learner\OfflinePackController::class,'page'])->name('offline');
    Route::get('offline-pack',[\App\Http\Controllers\Learner\OfflinePackController::class,'html'])->name('offline-pack');
    Route::get('offline-pack.json',[\App\Http\Controllers\Learner\OfflinePackController::class,'json'])->name('offline-pack.json');
    Route::get('offline-progress',[\App\Http\Controllers\Learner\OfflinePackController::class,'progressShow'])->middleware('auth')->name('offline-progress.show');
    Route::post('offline-progress',[\App\Http\Controllers\Learner\OfflinePackController::class,'progressSave'])->middleware(['auth','throttle:30,1'])->name('offline-progress.save');
    Route::view('library','learner.library-hub')->name('library.home');
    Route::view('licence-journey','learner.licence-journey')->name('licence-journey');
    Route::view('trial-prep','learner.trial-prep')->name('trial-prep');
    Route::get('library-search',[LibraryController::class,'search'])->name('library.search');
    Route::get('sign-flashcards',[LibraryController::class,'flashcards'])->name('flashcards');
    Route::get('library/{type}',[LibraryController::class,'index'])->name('library');
    Route::get('library/{type}/{id}',[LibraryController::class,'show'])->whereNumber('id')->name('detail');
    // Public accuracy reports (question, school, notice, ...):
    // guests may report without an account; submissions are throttled.
    Route::get('report/{type}/{id}',[SupportController::class,'reportForm'])->whereNumber('id')->name('report');
    Route::post('report/{type}/{id}',[SupportController::class,'report'])->whereNumber('id')->middleware('throttle:10,10')->name('report.store');
    Route::get('practice',[PracticeController::class,'index'])->name('practice');
    Route::get('login',[AuthController::class,'loginForm'])->name('login');
    Route::post('login',[AuthController::class,'login'])->middleware('throttle:api-login')->name('login.submit');
    Route::get('register',[AuthController::class,'registerForm'])->name('register');
    Route::post('register',[AuthController::class,'register'])->middleware('throttle:5,1')->name('register.submit');
    Route::post('logout',[AuthController::class,'logout'])->name('logout');
    // The private-lessons page itself is public: guests can browse the
    // school, instructor, vehicles and usual times. Only submitting a
    // request (and cancelling one) stays behind sign-in.
    Route::get('private-lessons', [\App\Http\Controllers\Learner\PrivateLessonController::class, 'index'])->name('private-lessons');
    Route::middleware(\App\Http\Middleware\LearnerSession::class)->group(function () {
        Route::post('lesson-payments/booking/{booking}',[\App\Http\Controllers\Learner\SchoolPaymentController::class,'checkout'])->whereNumber('booking')->middleware('throttle:5,1')->name('lesson-payment.checkout');
        Route::get('lesson-payments/{payment}',[\App\Http\Controllers\Learner\SchoolPaymentController::class,'show'])->name('lesson-payment.show');
        Route::post('lesson-payments/{payment}/start',[\App\Http\Controllers\Learner\SchoolPaymentController::class,'start'])->middleware('throttle:3,1')->name('lesson-payment.start');
        Route::post('lesson-payments/{payment}/verify',[\App\Http\Controllers\Learner\SchoolPaymentController::class,'verify'])->middleware('throttle:6,1')->name('lesson-payment.verify');
        Route::get('school-centre/{school}/report',[\App\Http\Controllers\School\ProgressController::class,'report'])->whereNumber('school')->name('school.report');
        Route::get('school-centre/{school}/students/{student}/readiness',[\App\Http\Controllers\School\ProgressController::class,'readiness'])->whereNumber('school')->whereNumber('student')->name('school.readiness');
        Route::post('school-centre/{school}/students/{student}/feedback',[\App\Http\Controllers\School\ProgressController::class,'feedback'])->whereNumber('school')->whereNumber('student')->middleware('throttle:30,1,school-feedback')->name('school.feedback');
        Route::post('driving-lessons/{lesson}/waitlist',[\App\Http\Controllers\Learner\BookingToolsController::class,'waitlist'])->whereNumber('lesson')->middleware('throttle:20,1,lesson-waitlist')->name('lessons.waitlist');
        Route::get('driving-lessons/bookings/{booking}/reschedule',[\App\Http\Controllers\Learner\BookingToolsController::class,'form'])->whereNumber('booking')->name('lessons.reschedule');
        Route::post('driving-lessons/bookings/{booking}/reschedule',[\App\Http\Controllers\Learner\BookingToolsController::class,'reschedule'])->whereNumber('booking')->middleware('throttle:10,1,lesson-reschedule')->name('lessons.reschedule.save');
        Route::get('school-centre/{school}/students', [\App\Http\Controllers\School\StudentRecordController::class,'index'])->whereNumber('school')->name('school.students');
        Route::get('school-centre/{school}/students/{student}', [\App\Http\Controllers\School\StudentRecordController::class,'show'])->whereNumber('school')->whereNumber('student')->name('school.students.show');
        Route::post('school-centre/{school}/students/{student}/{kind}', [\App\Http\Controllers\School\StudentRecordController::class,'save'])->whereNumber('school')->whereNumber('student')->middleware('throttle:30,1,school-student-records')->name('school.students.save');
        Route::get('school-centre', [\App\Http\Controllers\School\PartnerController::class,'index'])->name('school.centre');
        Route::post('schools/{school}/enroll', [\App\Http\Controllers\Learner\SchoolMapController::class,'enroll'])->whereNumber('school')->middleware('throttle:10,1')->name('schools.enroll');
        Route::post('schools/{school}/packages', [\App\Http\Controllers\Learner\SchoolMapController::class,'bookPackage'])->whereNumber('school')->middleware('throttle:10,1')->name('schools.packages');
        Route::post('schools/{school}/packages/{package}/cancel', [\App\Http\Controllers\Learner\SchoolMapController::class,'cancelPackage'])->whereNumber('school')->whereNumber('package')->middleware('throttle:10,1')->name('schools.packages.cancel');
        Route::post('schools/{school}/packages/swap-request', [\App\Http\Controllers\Learner\SchoolMapController::class,'requestPackageSwap'])->whereNumber('school')->middleware('throttle:10,1')->name('schools.packages.swap');
        Route::post('schools/{school}/packages/swap-requests/{swap}/accept', [\App\Http\Controllers\Learner\SchoolMapController::class,'acceptPackageSwap'])->whereNumber('school')->whereNumber('swap')->middleware('throttle:10,1')->name('schools.packages.swap.accept');
        Route::post('schools/{school}/packages/swap-requests/{swap}/decline', [\App\Http\Controllers\Learner\SchoolMapController::class,'declinePackageSwap'])->whereNumber('school')->whereNumber('swap')->middleware('throttle:10,1')->name('schools.packages.swap.decline');
        Route::post('schools/{school}/claim', [\App\Http\Controllers\Learner\SchoolMapController::class,'claim'])->whereNumber('school')->middleware('throttle:3,60,school-claims')->name('schools.claim');
        Route::post('schools/{school}/join-request', [\App\Http\Controllers\Learner\SchoolMapController::class,'joinRequest'])->whereNumber('school')->middleware('throttle:10,1')->name('schools.join-request');
        Route::post('school-centre/apply', [\App\Http\Controllers\School\PartnerController::class,'apply'])->middleware('throttle:3,60,school-applications')->name('school.apply');
        Route::post('school-centre/invitations/{invitation}', [\App\Http\Controllers\School\PartnerController::class,'invitation'])->whereNumber('invitation')->name('school.invitation');
        Route::post('school-centre/read', [\App\Http\Controllers\School\PartnerController::class,'read'])->name('school.read');
        Route::get('school-centre/{school}', [\App\Http\Controllers\School\PartnerController::class,'show'])->whereNumber('school')->name('school.partner');
        Route::post('school-centre/{school}/{action}', [\App\Http\Controllers\School\PartnerController::class,'action'])->whereNumber('school')->middleware('throttle:30,1')->name('school.action');
        Route::get('lesson-calendar', [\App\Http\Controllers\LessonCalendarController::class, 'index'])->name('calendar');
        Route::get('driving-lessons/bookings', [\App\Http\Controllers\Learner\DrivingLessonController::class, 'bookings'])->name('lessons.bookings');
        Route::post('driving-lessons/{lesson}/book', [\App\Http\Controllers\Learner\DrivingLessonController::class, 'book'])->whereNumber('lesson')->middleware('throttle:10,1')->name('lessons.book');
        Route::delete('driving-lessons/bookings/{booking}', [\App\Http\Controllers\Learner\DrivingLessonController::class, 'cancel'])->whereNumber('booking')->middleware('throttle:10,1')->name('lessons.cancel');
        Route::post('private-lessons', [\App\Http\Controllers\Learner\PrivateLessonController::class, 'store'])->middleware('throttle:10,1')->name('private-lessons.store');
        Route::post('private-lessons/{privateRequest}/cancel', [\App\Http\Controllers\Learner\PrivateLessonController::class, 'cancel'])->whereNumber('privateRequest')->middleware('throttle:10,1')->name('private-lessons.cancel');
        Route::post('private-lessons/{privateRequest}/accept-price', [\App\Http\Controllers\Learner\PrivateLessonController::class, 'acceptPrice'])->whereNumber('privateRequest')->middleware('throttle:10,1')->name('private-lessons.accept-price');
        Route::post('private-lessons/{privateRequest}/decline-price', [\App\Http\Controllers\Learner\PrivateLessonController::class, 'declinePrice'])->whereNumber('privateRequest')->middleware('throttle:10,1')->name('private-lessons.decline-price');
        Route::get('instructor/lessons', [\App\Http\Controllers\School\LessonController::class, 'index'])->name('instructor.lessons');
        Route::post('instructor/vehicles', [\App\Http\Controllers\School\LessonController::class, 'vehicle'])->middleware('throttle:10,1')->name('instructor.vehicles');
        Route::post('instructor/lessons', [\App\Http\Controllers\School\LessonController::class, 'store'])->middleware('throttle:20,1')->name('instructor.lessons.store');
        Route::post('instructor/lesson-schedules', [\App\Http\Controllers\School\LessonController::class, 'storeSchedule'])->middleware('throttle:10,1')->name('instructor.lesson-schedules.store');
        Route::post('instructor/lesson-schedules/{schedule}/toggle', [\App\Http\Controllers\School\LessonController::class, 'toggleSchedule'])->whereNumber('schedule')->middleware('throttle:10,1')->name('instructor.lesson-schedules.toggle');
        Route::delete('instructor/lesson-schedules/{schedule}', [\App\Http\Controllers\School\LessonController::class, 'destroySchedule'])->whereNumber('schedule')->middleware('throttle:10,1')->name('instructor.lesson-schedules.destroy');
        Route::delete('instructor/lessons/{lesson}', [\App\Http\Controllers\School\LessonController::class, 'cancel'])->whereNumber('lesson')->middleware('throttle:10,1')->name('instructor.lessons.cancel');
        Route::post('instructor/private-lesson-requests/{privateRequest}/accept', [\App\Http\Controllers\School\LessonController::class, 'acceptRequest'])->whereNumber('privateRequest')->middleware('throttle:10,1')->name('instructor.private-lesson-requests.accept');
        Route::post('instructor/private-lesson-requests/{privateRequest}/decline', [\App\Http\Controllers\School\LessonController::class, 'declineRequest'])->whereNumber('privateRequest')->middleware('throttle:10,1')->name('instructor.private-lesson-requests.decline');
        Route::middleware(\App\Http\Middleware\RequireSchoolStaff::class)->group(function () {
            Route::get('school', [\App\Http\Controllers\School\DashboardController::class, 'index'])->name('school.dashboard');
            Route::post('school/enroll', [\App\Http\Controllers\School\DashboardController::class, 'enroll'])->middleware('throttle:20,1')->name('school.enroll');
            Route::delete('school/members/{membership}', [\App\Http\Controllers\School\DashboardController::class, 'remove'])->whereNumber('membership')->middleware('throttle:20,1')->name('school.members.remove');
        });
        Route::get('premium/payments',[\App\Http\Controllers\Learner\PaymentController::class,'index'])->name('payments');
        Route::post('premium/checkout',[\App\Http\Controllers\Learner\PaymentController::class,'checkout'])->middleware('throttle:3,1,premium-payment')->name('payments.checkout');
        Route::post('premium/manual',[\App\Http\Controllers\Learner\PaymentController::class,'manual'])->middleware('throttle:3,1,premium-payment')->name('payments.manual');
        Route::get('premium/payments/{id}',[\App\Http\Controllers\Learner\PaymentController::class,'show'])->name('payments.show');
        Route::get('premium/payments/{id}/return',[\App\Http\Controllers\Learner\PaymentController::class,'verify'])->middleware('throttle:6,1,payment-check')->name('payments.return');
        Route::post('premium/payments/{id}/verify',[\App\Http\Controllers\Learner\PaymentController::class,'verify'])->middleware('throttle:6,1,payment-check')->name('payments.verify');
        Route::post('premium/request',[\App\Http\Controllers\Learner\PremiumController::class,'requestUpgrade'])->middleware('throttle:3,1,premium-upgrade')->name('premium.request');
        // Simple mistake review is free; only the personalized set and
        // AI coach on that page are Premium (premium/revision kept for
        // existing links).
        Route::get('revision',[\App\Http\Controllers\Learner\PremiumController::class,'modules'])->name('revision');
        Route::middleware(\App\Http\Middleware\RequirePremium::class)->group(function(){
            Route::get('premium/revision',[\App\Http\Controllers\Learner\PremiumController::class,'modules'])->name('premium.modules');
            Route::get('premium/chat',[\App\Http\Controllers\Learner\PremiumController::class,'chat'])->name('premium.chat');
            Route::post('premium/chat',[\App\Http\Controllers\Learner\PremiumController::class,'message'])->middleware('throttle:5,1,premium-chat')->name('premium.message');
        });
        Route::get('mfa/challenge',[\App\Http\Controllers\Learner\MfaController::class,'challenge'])->name('mfa.challenge');
        Route::post('mfa/challenge',[\App\Http\Controllers\Learner\MfaController::class,'verify'])->middleware('throttle:5,1,mfa')->name('mfa.verify');
        Route::post('mfa/setup',[\App\Http\Controllers\Learner\MfaController::class,'setup'])->middleware('throttle:5,1,mfa-setup')->name('mfa.setup');
        Route::post('mfa/enable',[\App\Http\Controllers\Learner\MfaController::class,'enable'])->middleware('throttle:5,1,mfa-setup')->name('mfa.enable');
        Route::delete('mfa',[\App\Http\Controllers\Learner\MfaController::class,'disable'])->middleware('throttle:5,1,mfa-disable')->name('mfa.disable');
        Route::post('auth/google/connect',[\App\Http\Controllers\Learner\GoogleLoginController::class,'connect'])->middleware('throttle:5,1,google-connect')->name('google.connect');
        Route::delete('auth/google',[\App\Http\Controllers\Learner\GoogleLoginController::class,'disconnect'])->middleware('throttle:5,1,google-connect')->name('google.disconnect');
        Route::post('settings/phone-number-nudge/dismiss',[\App\Http\Controllers\Learner\SettingsController::class,'dismissPhoneNumberNudge'])->middleware('throttle:10,1')->name('settings.phone-number-nudge.dismiss');
        Route::patch('settings/detail/{field}',[\App\Http\Controllers\Learner\SettingsController::class,'detail'])->middleware('throttle:10,1')->name('settings.detail');
        Route::post('verify-email',[\App\Http\Controllers\Learner\EmailSecurityController::class,'send'])->middleware('throttle:3,1')->name('verification.send');
        Route::get('verify-email/{id}/{hash}',[\App\Http\Controllers\Learner\EmailSecurityController::class,'verify'])->middleware(['signed','throttle:6,1'])->name('verification.verify');
        Route::get('settings',[\App\Http\Controllers\Learner\SettingsController::class,'edit'])->name('settings');
        Route::patch('settings/profile',[\App\Http\Controllers\Learner\SettingsController::class,'profile'])->middleware('throttle:10,1')->name('settings.profile');
        Route::patch('settings/avatar',[\App\Http\Controllers\Learner\SettingsController::class,'avatar'])->middleware('throttle:10,1')->name('settings.avatar');
        Route::put('settings/password',[\App\Http\Controllers\Learner\SettingsController::class,'password'])->middleware('throttle:5,1')->name('settings.password');
        Route::get('account',[LibraryController::class,'account'])->name('account');
        Route::get('saved',[\App\Http\Controllers\Learner\BookmarkController::class,'index'])->name('saved');
        Route::get('review',[\App\Http\Controllers\Learner\ReviewController::class,'index'])->name('review');
        Route::post('review/signs/import',[\App\Http\Controllers\Learner\ReviewController::class,'importSigns'])->middleware('throttle:10,1')->name('review.signs.import');
        Route::post('review/signs/{sign}',[\App\Http\Controllers\Learner\ReviewController::class,'markSign'])->whereNumber('sign')->middleware('throttle:60,1')->name('review.sign');
        Route::post('review/plan',[\App\Http\Controllers\Learner\ReviewController::class,'savePlan'])->middleware('throttle:10,1')->name('review.plan');
        Route::get('notifications',[\App\Http\Controllers\Learner\NotificationController::class,'index'])->name('notifications');
        Route::get('notifications/{id}',[\App\Http\Controllers\Learner\NotificationController::class,'open'])->whereNumber('id')->name('notifications.open');
        Route::post('push-subscriptions',[\App\Http\Controllers\Learner\PushSubscriptionController::class,'store'])->middleware('throttle:10,1')->name('push-subscriptions.store');
        Route::delete('push-subscriptions',[\App\Http\Controllers\Learner\PushSubscriptionController::class,'destroy'])->middleware('throttle:10,1')->name('push-subscriptions.destroy');
        Route::post('notifications/read-all',[\App\Http\Controllers\Learner\NotificationController::class,'markAllRead'])->middleware('throttle:10,1')->name('notifications.read-all');
        Route::post('saved/{type}/{id}',[\App\Http\Controllers\Learner\BookmarkController::class,'store'])->whereNumber('id')->middleware('throttle:30,1')->name('saved.store');
        Route::delete('saved/{id}',[\App\Http\Controllers\Learner\BookmarkController::class,'destroy'])->whereNumber('id')->name('saved.destroy');
        Route::patch('practice/{id}/draft',[PracticeController::class,'saveDraft'])->whereNumber('id')->middleware('throttle:60,1')->name('practice.draft');
        Route::post('practice/start',[PracticeController::class,'start'])->middleware('throttle:10,1')->name('practice.start');
        Route::get('practice/{id}',[PracticeController::class,'show'])->whereNumber('id')->name('practice.attempt');
        Route::post('practice/{id}',[PracticeController::class,'submit'])->whereNumber('id')->name('practice.submit');
        Route::post('practice/{id}/explain',[PracticeController::class,'explain'])->whereNumber('id')->middleware('throttle:10,1')->name('practice.explain');
        Route::get('support',[SupportController::class,'index'])->name('support');
        Route::post('support',[SupportController::class,'store'])->middleware('throttle:10,10')->name('support.store');
        Route::get('support/{id}',[SupportController::class,'show'])->whereNumber('id')->name('support.show');
        Route::post('support/{id}',[SupportController::class,'reply'])->whereNumber('id')->middleware('throttle:10,10')->name('support.reply');
    });
});

Route::get('learn/mobile/connect/{id}',[\App\Http\Controllers\API\MobileBrowserController::class,'connect'])->name('learn.mobile.connect')->middleware('throttle:10,1');
Route::post('learn/mobile/connect/{id}',[\App\Http\Controllers\API\MobileBrowserController::class,'approve'])->name('learn.mobile.approve')->middleware(['auth','throttle:5,1']);
Route::get('learn/mobile/handoff/{id}',[\App\Http\Controllers\API\MobileBrowserController::class,'handoffForm'])->name('learn.mobile.handoff')->middleware('throttle:10,1');
Route::post('learn/mobile/handoff/{id}',[\App\Http\Controllers\API\MobileBrowserController::class,'accept'])->name('learn.mobile.accept')->middleware('throttle:5,1');

Route::get('learn/practice-archive',function(\Illuminate\Http\Request $request){
    return view('learner.practice-archive',['records'=>\App\Models\UserHistory::where('user_id',$request->user()->id)->latest('id')->paginate(20)]);
})->middleware(\App\Http\Middleware\LearnerSession::class)->name('learn.practice.archive');
