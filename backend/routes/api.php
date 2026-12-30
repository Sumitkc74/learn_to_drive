<?php
// School web and mobile workflows use the same controller and authorization rules.
\Illuminate\Support\Facades\Route::prefix('school-centre')->middleware([\App\Http\Middleware\ForceJsonResponse::class, 'auth:sanctum', \App\Http\Middleware\MobileLearner::class, \App\Http\Middleware\DemoReadOnly::class, 'throttle:60,1'])->group(function () {
    $progress=\App\Http\Controllers\School\ProgressController::class;
    \Illuminate\Support\Facades\Route::get('{school}/report',[$progress,'report'])->whereNumber('school');
    \Illuminate\Support\Facades\Route::get('{school}/students/{student}/readiness',[$progress,'readiness'])->whereNumber('school')->whereNumber('student');
    \Illuminate\Support\Facades\Route::post('{school}/students/{student}/feedback',[$progress,'feedback'])->whereNumber('school')->whereNumber('student');
    $records=\App\Http\Controllers\School\StudentRecordController::class;
    \Illuminate\Support\Facades\Route::get('{school}/students',[$records,'index'])->whereNumber('school');
    \Illuminate\Support\Facades\Route::get('{school}/students/{student}',[$records,'show'])->whereNumber('school')->whereNumber('student');
    \Illuminate\Support\Facades\Route::post('{school}/students/{student}/{kind}',[$records,'save'])->whereNumber('school')->whereNumber('student');
    $c=\App\Http\Controllers\School\PartnerController::class;
    \Illuminate\Support\Facades\Route::get('/',[$c,'index']);
    \Illuminate\Support\Facades\Route::post('apply',[$c,'apply'])->middleware('throttle:3,60,school-applications');
    \Illuminate\Support\Facades\Route::post('invitations/{invitation}',[$c,'invitation'])->whereNumber('invitation');
    \Illuminate\Support\Facades\Route::post('read',[$c,'read']);
    \Illuminate\Support\Facades\Route::get('{school}',[$c,'show'])->whereNumber('school');
    \Illuminate\Support\Facades\Route::post('{school}/{action}',[$c,'action'])->whereNumber('school');
});

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\QuestionController;
use App\Http\Controllers\API\TrafficSignController;
use App\Http\Controllers\API\ExamPaperController;
use App\Http\Controllers\API\VisionTestController;
use App\Http\Controllers\API\ExamInformationController;
use App\Http\Controllers\API\TutorialController;
use App\Http\Controllers\API\NoticeController;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\UserHistoryController;
use App\Http\Controllers\API\PaymentController;
use App\Http\Controllers\API\AppConfigurationController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:api-register');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:api-login');

Route::get('/trafficSign', [TrafficSignController::class, 'index']);
Route::get('/examPaper', [ExamPaperController::class, 'index']);
Route::get('/visionTest', [VisionTestController::class, 'index']);
Route::get('/examInformation', [ExamInformationController::class, 'index']);
Route::get('/question', [QuestionController::class, 'index']);
Route::get('/tutorial', [TutorialController::class, 'index']);
Route::get('/notice', [NoticeController::class, 'index']);
Route::get('/configuration', [AppConfigurationController::class, 'index']);

// MobileLearner also rejects suspended (is_active=false) accounts, so
// a token issued before suspension cannot keep using the legacy API.
Route::middleware(['auth:sanctum', \App\Http\Middleware\MobileLearner::class, \App\Http\Middleware\DemoReadOnly::class])->group(function () {
    Route::get('/support-tickets', [\App\Http\Controllers\API\SupportController::class, 'index']);
    Route::post('/support-tickets', [\App\Http\Controllers\API\SupportController::class, 'store'])->middleware('throttle:5,10');
    Route::get('/support-tickets/{ticket}', [\App\Http\Controllers\API\SupportController::class, 'show'])->whereNumber('ticket');
    Route::post('/support-tickets/{ticket}/replies', [\App\Http\Controllers\API\SupportController::class, 'reply'])->whereNumber('ticket')->middleware('throttle:10,10');
    Route::post('/content/{type}/{id}/report', [\App\Http\Controllers\API\SupportController::class, 'report'])->whereNumber('id')->middleware('throttle:10,10');
    Route::get('/user', fn (Request $request) => $request->user()->only(['id','name','email','phoneNumber','role','profileImage','email_verified_at','premium_until','created_at']));
    Route::put('/auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:api-password');
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/userHistory', [UserHistoryController::class, 'recordHistory']);
    Route::get('/userHistory', [UserHistoryController::class, 'displayHistory']);
    Route::post('/payment', [PaymentController::class, 'payment'])->middleware('throttle:3,1');
});


Route::prefix('learner')->middleware([\App\Http\Middleware\ForceJsonResponse::class, \App\Http\Middleware\MobileLearner::class])->group(function () {
    $controller = \App\Http\Controllers\API\LearnerController::class;
    $practice = \App\Http\Controllers\Learner\PracticeController::class;
    Route::get('catalog', [$controller,'catalog']);
    $driving = \App\Http\Controllers\API\MobileDrivingController::class;
    Route::get('courses', [$driving,'courses']);
    Route::get('schools', [$driving,'schools']);
    Route::get('schools-compare', [$driving,'compareSchools']);
    Route::get('schools/{school}', [$driving,'school'])->whereNumber('school');
    Route::get('sample-questions', [$driving,'sampleQuestions']);
    Route::get('library-search', [$controller,'librarySearch']);
    Route::get('offline-pack', [$controller,'offlinePack']);
    Route::post('demo-login/{kind}', [\App\Http\Controllers\Learner\DemoLoginController::class,'api'])->whereIn('kind',['student','admin','learner','premium','owner','instructor'])->middleware('throttle:10,1');
    Route::get('library/{type}', [$controller,'library']);
    Route::get('library/{type}/{id}', [$controller,'detail'])->whereNumber('id');
    Route::middleware(['auth:sanctum', \App\Http\Middleware\MobileLearner::class, \App\Http\Middleware\DemoReadOnly::class])->group(function () use ($controller,$practice,$driving) {
        Route::get('calendar', [\App\Http\Controllers\LessonCalendarController::class, 'mobile'])->middleware('throttle:60,1');
        Route::get('bookings', [$driving,'bookings']);
        Route::post('courses/{lesson}/book', [$driving,'book'])->whereNumber('lesson')->middleware('throttle:10,1');
        Route::delete('bookings/{booking}', [$driving,'cancelBooking'])->whereNumber('booking')->middleware('throttle:10,1');
        Route::post('courses/{lesson}/waitlist', [$driving,'waitlist'])->whereNumber('lesson')->middleware('throttle:20,1');
        Route::post('schools/{school}/enroll', [$driving,'enroll'])->whereNumber('school')->middleware('throttle:10,1');
        Route::post('schools/{school}/packages', [$driving,'bookPackage'])->whereNumber('school')->middleware('throttle:10,1');
        Route::post('schools/{school}/packages/{package}/cancel', [$driving,'cancelPackage'])->whereNumber('school')->whereNumber('package')->middleware('throttle:10,1');
        Route::post('schools/{school}/packages/swap-request', [$driving,'requestSwap'])->whereNumber('school')->middleware('throttle:10,1');
        Route::post('schools/{school}/packages/swap-requests/{swap}/accept', [$driving,'acceptSwap'])->whereNumber('school')->whereNumber('swap')->middleware('throttle:10,1');
        Route::post('schools/{school}/packages/swap-requests/{swap}/decline', [$driving,'declineSwap'])->whereNumber('school')->whereNumber('swap')->middleware('throttle:10,1');
        Route::get('account', [$controller,'account']);
        $account=\App\Http\Controllers\API\LearnerAccountController::class;
        Route::patch('settings/{field}',[$account,'detail'])->middleware('throttle:10,1');
        Route::post('verify-email',[$account,'verification'])->middleware('throttle:3,1');
        Route::post('mfa/setup',[$account,'setup'])->middleware('throttle:5,1');
        Route::post('mfa/enable',[$account,'enable'])->middleware('throttle:5,1');
        Route::delete('mfa',[$account,'disable'])->middleware('throttle:5,1');

        Route::get('saved', [$controller,'saved']);
        Route::post('saved/{type}/{id}', [$controller,'save'])->whereNumber('id')->middleware('throttle:30,1');
        Route::delete('saved/{id}', [$controller,'unsave'])->whereNumber('id');
        Route::post('practice', [$practice,'start'])->middleware('throttle:10,1');
        Route::get('practice/{id}', [$practice,'show'])->whereNumber('id');
        Route::patch('practice/{id}', [$practice,'saveDraft'])->whereNumber('id');
        Route::post('practice/{id}', [$practice,'submit'])->whereNumber('id');
        Route::post('premium/request',[\App\Http\Controllers\Learner\PremiumController::class,'requestUpgrade'])->middleware('throttle:3,1');
        Route::get('payments', [$controller,'payments']);
        Route::post('payments/{id}/verify', [$controller,'verifyPayment'])->middleware('throttle:6,1');
        Route::get('revision', [$controller,'revision']);
        Route::get('chat', [$controller,'chat']);
        Route::post('chat', function (\Illuminate\Http\Request $request) {
            abort_unless($request->user()->hasPremium(),403);
            return app(\App\Http\Controllers\Learner\PremiumController::class)->message($request,app(\App\Services\LearnerChat::class),app(\App\Services\PracticeRevision::class));
        })->middleware('throttle:5,1');
    });
});

Route::post('auth/forgot-password', [\App\Http\Controllers\API\LearnerAccountController::class,'forgot'])->middleware('throttle:3,1');

Route::post('mobile/login/start',[\App\Http\Controllers\API\MobileBrowserController::class,'start'])->middleware('throttle:5,1');
Route::post('mobile/login/exchange',[\App\Http\Controllers\API\MobileBrowserController::class,'exchange'])->middleware('throttle:10,1');
Route::post('mobile/handoff',[\App\Http\Controllers\API\MobileBrowserController::class,'handoff'])->middleware(['auth:sanctum',\App\Http\Middleware\MobileLearner::class,'throttle:5,1']);
