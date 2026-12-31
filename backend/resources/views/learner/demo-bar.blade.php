@auth
@if(auth()->user()->is_demo)
<style>.demo-bar{position:sticky;top:0;z-index:1060;display:flex;gap:.75rem;align-items:center;flex-wrap:wrap;padding:.55rem 1rem;background:#fff3cd;color:#664d03;border-bottom:1px solid #ffecb5}.demo-bar form{margin:0}.demo-bar button{font:inherit;font-weight:600;background:transparent;border:0;color:inherit;cursor:pointer}.demo-switch{position:relative}.demo-switch>div{position:absolute;right:0;top:calc(100% + .4rem);background:#fff;color:#222;border:1px solid #ddd;border-radius:.6rem;padding:.5rem;min-width:12rem;z-index:2}.demo-switch button{display:block;width:100%;text-align:left}.demo-bar-note{font-size:.85em}</style><div class="demo-bar" role="status" aria-label="{{ __('Demo session') }}">
 <strong>{{ __('Demo: :role', ['role' => __(\App\Services\DemoSessionService::roleLabel(auth()->user()->demo_role))]) }}</strong>
 <details class="demo-switch"><summary>{{ __('Switch role') }}</summary><div>
 @foreach(\App\Services\DemoSessionService::ROLES as $key => $role)
  <form method="post" action="{{ route('learn.demo.switch', $key) }}">@csrf<button type="submit" @disabled(auth()->user()->demo_role === $key)>{{ __($role['label']) }}</button></form>
 @endforeach
 </div></details>
 <form method="post" action="{{ route('learn.demo.reset') }}">@csrf<button type="submit" title="{{ __('Reset keeps the time left in this demo. It does not add another 24 hours.') }}">{{ __('Reset') }}</button></form>
 <span class="demo-bar-note">{{ __('Reset keeps the time left — it does not add another 24 hours.') }}</span>
 <form method="post" action="{{ route('learn.demo.exit') }}">@csrf<button type="submit">{{ __('Exit') }}</button></form>
</div>
@endif
@endauth
