<?php
namespace App\Http\Controllers\Learner;
use App\Models\User;
use App\Support\LearnerIntendedRedirect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
class GoogleLoginController extends \App\Http\Controllers\Controller {
    private function available() { abort_unless(config('services.google.client_id') && config('services.google.client_secret') && config('services.google.redirect'),503,__('Google sign-in is not configured yet.')); }
    public function redirect(Request $request) {
        $this->available();
        if($request->user())return redirect()->route('learn.settings');
        $request->session()->put('google_flow',['expires'=>time()+600,'link'=>null]);
        return Socialite::driver('google')->redirect();
    }
    public function connect(Request $request) {
        $this->available();$request->validate(['current_password'=>['required','current_password:web']]);
        $request->session()->put('google_flow',['expires'=>time()+600,'link'=>$request->user()->id]);
        return Socialite::driver('google')->redirect();
    }
    public function callback(Request $request) {
        $this->available();$flow=$request->session()->pull('google_flow');
        if(!$flow || $flow['expires']<time())return redirect()->route('learn.login')->with('error',__('Google sign-in expired. Please start again.'));
        try { $google=Socialite::driver('google')->user(); }
        catch(\Throwable $e) { return redirect()->route('learn.login')->with('error',__('Google sign-in was cancelled or could not be completed. Please try again.')); }
        if(empty($google->user['email_verified']) || !$google->getId() || !filter_var($google->getEmail(),FILTER_VALIDATE_EMAIL))return redirect()->route('learn.login')->with('error',__('Google must provide a verified email address.'));
        $linked=User::where('google_id',$google->getId())->first();
        if($flow['link']) {
            abort_unless($request->user()?->id===$flow['link'] && $request->user()->is_active,403);
            if($linked && $linked->id!==$flow['link'])return redirect()->route('learn.settings')->with('error',__('That Google account is already connected to another account.'));
            try { $request->user()->forceFill(['google_id'=>$google->getId()])->save(); }
            catch(\Illuminate\Database\QueryException $e) { return redirect()->route('learn.settings')->with('error',__('That Google account is already connected to another account.')); }
            return redirect()->route('learn.settings')->with('success',__('Google account connected.'));
        }
        if($request->user())return redirect()->route('learn.settings');
        if($linked) {
            if(!$linked->is_active)return redirect()->route('learn.login')->with('error',__('This account is unavailable.'));
            Auth::login($linked);$request->session()->regenerate();$request->session()->forget(['mfa_verified','admin_ai_chat_history']);
            $linked->update(['last_login_at'=>now()]);
            if($linked->mfa_secret)return redirect()->route('learn.mfa.challenge');
            if($intended=LearnerIntendedRedirect::pull($request))return redirect()->to($intended);
            return redirect()->route($this->landingRoute($linked));
        }
        if(User::emailTakenByAnother($google->getEmail()))return redirect()->route('learn.login')->with('error',__('An account already uses this email. Sign in with your password, then connect Google in Account settings.'));
        $request->session()->put('google_signup',['id'=>$google->getId(),'email'=>User::normalizeEmail($google->getEmail()),'name'=>Str::limit($google->getName() ?: 'Learner',100,''),'expires'=>time()+600]);
        return redirect()->route('learn.google.finish');
    }
    // Mirror password login: Admins to the admin dashboard, school
    // staff to their school dashboard (centre when their school is
    // not Approved yet, where the dashboard would refuse them),
    // everyone else to the learner account.
    private function landingRoute(User $user):string {
        if($user->role==='Admin')return 'adminDashboard';
        if($user->schoolMembershipsForStaff()->whereHas('school',fn($q)=>$q->where('status','Approved'))->exists())return 'learn.school.dashboard';
        if($user->schoolMembershipsForStaff()->exists())return 'learn.school.centre';
        return 'learn.account';
    }
    public function finishForm(Request $request) {
        $data=$request->session()->get('google_signup');abort_unless($data && $data['expires']>=time(),419);
        return response()->view('learner.google-finish',['google'=>$data])->header('Cache-Control','private, no-store');
    }
    public function finish(Request $request) {
        abort_if((bool)$request->user(),409);
        $google=$request->session()->get('google_signup');abort_unless($google && $google['expires']>=time(),419);
        $data=$request->validate(['name'=>'required|string|max:100','terms'=>['accepted'],'age'=>['accepted']]);
        unset($data['terms']);unset($data['age']);
        $google['email']=User::normalizeEmail($google['email']);
        if(User::emailTakenByAnother($google['email']) || User::where('google_id',$google['id'])->exists())return redirect()->route('learn.login')->with('error',__('This account already exists. Sign in to continue.'));
        $user=new User(['name'=>$data['name'],'email'=>$google['email'],'phoneNumber'=>null,'password'=>null,'role'=>'User','is_active'=>true,'profileImage'=>'dist/img/avatar.png']);
        try { $user->forceFill(['google_id'=>$google['id'],'email_verified_at'=>now()])->save(); }
        catch(\Illuminate\Database\QueryException $e) { return redirect()->route('learn.login')->with('error',__('This account already exists. Sign in to continue.')); }
        $request->session()->forget('google_signup');Auth::login($user);$request->session()->regenerate();$request->session()->forget('admin_ai_chat_history');
        if($intended=LearnerIntendedRedirect::pull($request))return redirect()->to($intended);
        return redirect()->route('learn.account')->with('success',__('Your account is ready. You can sign in with Google.'));
    }
    public function disconnect(Request $request) {
        if(!$request->user()->password)return back()->with('error',__('Set a password in Account settings before disconnecting Google.'));
        $request->validate(['current_password'=>['required','current_password:web']]);
        $request->user()->forceFill(['google_id'=>null])->save();
        return back()->with('success',__('Google disconnected. Use your email and password to sign in.'));
    }
}
