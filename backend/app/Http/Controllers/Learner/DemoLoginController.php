<?php
namespace App\Http\Controllers\Learner;
use App\Services\{DemoSessionService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
/** One-click private demo copy per visitor. Role switches reuse the
 * same 24-hour session graph; demo admin stays read-only. */
class DemoLoginController extends \App\Http\Controllers\Controller {
 public function role(Request $request,string $role) {
  abort_unless(array_key_exists($role,DemoSessionService::ROLES),404);
  [$session,$token]=app(DemoSessionService::class)->resolve($request);
  $user=$session->userForRole($role); abort_unless($user,404);
  $session->forceFill(['last_role'=>$role])->save();
  Auth::login($user); $request->session()->regenerate();
  return redirect()->to($this->destination($role,$session))
   ->with('status',__('Demo: :role. This private copy expires within 24 hours and never affects real users.',['role'=>__(DemoSessionService::roleLabel($role))]))
   ->withCookie(app(DemoSessionService::class)->cookie($token,$session,$request));
 }
 public function student(Request $request){return $this->role($request,'premium');}
 public function admin(Request $request){return $this->role($request,'admin');}
 public function switchRole(Request $request,string $role){return $this->role($request,$role);}
 public function reset(Request $request) {
  $service=app(DemoSessionService::class); $session=$service->fromRequest($request);
  abort_unless($session && $request->user()?->is_demo && (int)$request->user()->demo_session_id===(int)$session->id,403);
  $role=$request->user()->demo_role ?: 'learner';
  Auth::logout();
  try { $session=$service->reset($session); }
  catch (\RuntimeException $e) {
   return redirect()->route('learn.demo')->with('status',__('This demo copy has expired. Start a fresh demo.'))
    ->withCookie(cookie()->forget(DemoSessionService::COOKIE));
  }
  $user=$session->userForRole($role);
  Auth::login($user); $request->session()->regenerate();
  return redirect()->to($this->destination($role,$session))->with('status',__('Demo reset. You have a fresh private copy.'));
 }
 public function exit(Request $request) {
  $service=app(DemoSessionService::class); $session=$service->fromRequest($request);
  $user=$request->user();
  if ($user && !$user->is_demo) {
   // Real account with a stale demo cookie: closing the demo must
   // not log the real user out or delete the demo graph.
   return redirect()->route('learn.demo')
    ->withCookie(cookie()->forget(DemoSessionService::COOKIE));
  }
  Auth::logout(); $request->session()->invalidate(); $request->session()->regenerateToken();
  if ($user?->demo_session_id) {
   // Delete the graph this demo user belongs to, even if the
   // cookie points at a different visitor's session (tab mix-up):
   // that other session is left untouched.
   \App\Models\DemoSession::whereKey($user->demo_session_id)->get()->each->delete();
  } elseif ($session) {
   $session->delete();
  }
  return redirect()->route('learn.demo')->with('status',__('Demo closed and its private data deleted.'))
   ->withCookie(cookie()->forget(DemoSessionService::COOKIE));
 }
 public function api(Request $request,string $kind) {
  $role=match($kind){'student'=>'premium','admin'=>'admin',default=>$kind};
  abort_unless(array_key_exists($role,DemoSessionService::ROLES),404);
  [$session,$token]=app(DemoSessionService::class)->resolve($request);
  $user=$session->userForRole($role); abort_unless($user,404);
  $session->forceFill(['last_role'=>$role])->save();
  $expiresAt=$session->expires_at;
  $access=$user->createToken('Demo Access Token',['*','mfa-verified'],$expiresAt);
  $payload=['user'=>[...$user->only(['id','name','email','phoneNumber','role','profileImage']),
    'is_demo'=>true,'demo_role'=>$role,'premium'=>$user->hasPremium(),'read_only'=>$role==='admin'],
   'demo'=>['role'=>$role,'expires_at'=>$expiresAt->toIso8601String(),'school_id'=>$session->school_id,
    'sample_data_label'=>\App\Services\SampleSchoolData::LABEL],
   'token'=>['access_token'=>$access->plainTextToken,'token_type'=>'Bearer','expires_at'=>$expiresAt->toIso8601String()]];
  return response()->json(['status'=>true,'message'=>__('You are exploring a private demo copy. Nothing here affects real users.'),
   'data'=>$payload,...$payload])->withCookie(app(DemoSessionService::class)->cookie($token,$session,$request));
 }
 private function destination(string $role,$session): string {
  return match($role){
   'admin'=>route('adminDashboard'),
   'owner'=>$session->school_id ? route('learn.school.dashboard',['school_id'=>$session->school_id]) : route('learn.demo'),
   'instructor'=>$session->school_id?route('learn.instructor.lessons'):route('learn.demo'),
   default=>route('learn.account'),
  };
 }
}
