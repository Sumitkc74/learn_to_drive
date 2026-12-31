<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\AppSetting;
use App\Support\AdminTable;
use App\Support\DemoPrivacy;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    //
    public function __construct()
    {
        $this->middleware('auth');
    }

    //show users from database
    public function allUser(Request $request)
    {
        $demoAdmin = DemoPrivacy::isDemoAdmin();
        // Demo admin lists only its visitor copy (the five synthetic
        // role accounts, shown as-is); real accounts are not listed
        // or searchable at all. The demo=1 filter is ignored for
        // them so it cannot widen the scope to other visitors.
        // Only the columns the list renders, with creator and media
        // eager-loaded: avatar_url reads the media relation, so
        // without this every row lazy-loads its own media query.
        $query = ($demoAdmin
            ? DemoPrivacy::visitorUsers()
            : User::when($request->query('demo') === '1', fn ($q) => $q->where('is_demo', true), fn ($q) => $q->notDemo()))
            ->select(['id', 'name', 'email', 'phoneNumber', 'role', 'is_active', 'is_seed_admin', 'created_by', 'created_at'])
            ->with(['creator:id,name,demo_session_id', 'media']);
        $users = AdminTable::paginate(
            $query,
            $request,
            $demoAdmin ? ['name', 'role'] : ['name', 'email', 'phoneNumber', 'role'],
            ['id', 'name', 'email', 'role', 'is_active', 'last_login_at', 'created_at'],
            [
                'role' => ['allowed' => ['User', 'PremiumUser', 'Admin']],
                'verification' => [
                    'allowed' => ['verified', 'email_unverified', 'phone_unverified'],
                    'apply' => function ($query, $value) {
                        if ($value === 'verified') {
                            $query->whereNotNull('email_verified_at')->whereNotNull('phone_verified_at');
                        } elseif ($value === 'email_unverified') {
                            $query->whereNull('email_verified_at');
                        } else {
                            $query->whereNull('phone_verified_at');
                        }
                    },
                ],
                'account_status' => [
                    'allowed' => ['active', 'suspended'],
                    'apply' => fn ($query, $value) => $query->where('is_active', $value === 'active'),
                ],
                'premium' => [
                    'allowed' => ['1'],
                    'apply' => fn ($query, $value) => $query->withPremiumAccess(),
                ],
                'joined' => [
                    'allowed' => ['this_month'],
                    'apply' => fn ($query, $value) => $query->where('created_at', '>=', now()->startOfMonth()),
                ],
            ]
        );
        foreach ($users->items() as $row) {
            // Prime each media row's parent so avatar_url generation
            // does not query the owner again per row.
            foreach ($row->media as $media) {
                $media->setRelation('model', $row);
            }
            if ($demoAdmin && $row->creator && ! DemoPrivacy::isVisitorUser($row->creator)) {
                // Visitor accounts are synthetic; only a creator outside
                // the copy (should not happen) would still be masked.
                DemoPrivacy::maskUser($row->creator);
            }
        }

        return view('admin.crud.users.showUser', compact('users'));
    }

    //show form to add user to database
    public function addUser()
    {
        // Write form: hidden from the read-only demo admin.
        abort_if(DemoPrivacy::isDemoAdmin(), 403, 'Demo admin accounts are read-only.');

        return view('admin.crud.users.addUser');
    }

    public function showUser($id)
    {
        $user = User::with(['creator', 'histories' => fn ($query) => $query->latest()])->findOrFail($id);

        if (!$user->canBeManagedBy(auth()->user())) {
            abort(403, 'You are not allowed to view this account.');
        }

        if (DemoPrivacy::isDemoAdmin()) {
            // Outside the visitor copy the record does not exist for
            // a demo admin (404, not a masked real record).
            abort_unless(DemoPrivacy::isVisitorUser($user), 404);
            if ($user->relationLoaded('creator') && $user->creator && ! DemoPrivacy::isVisitorUser($user->creator)) {
                DemoPrivacy::maskUser($user->creator);
            }
        }

        $attempts = $user->histories;
        $summary = [
            'attempts' => $attempts->count(),
            'average' => $attempts->count() ? (int) round($attempts->avg('score_percentage')) : 0,
            'best' => $attempts->max('score_percentage') ?? 0,
            'questions' => $attempts->sum('question_count'),
        ];

        return view('admin.crud.users.user-details', compact('user', 'attempts', 'summary'));
    }

    //add user to database
    public function insertUser(Request $request)
    {
        $allowedRoles = auth()->user()->is_seed_admin
            ? 'in:User,PremiumUser,Admin'
            : 'in:User,PremiumUser';

        if (is_string($request->input('email'))) {
            $request->merge(['email' => User::normalizeEmail($request->input('email'))]);
        }

        $sanitized = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phoneNumber' => ['required', 'digits:10'],
            'role' => ['required', $allowedRoles],
            'password' => ['required', 'confirmed', Password::min(8)],
            'profileImage' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:'.AppSetting::imageLimitKb()],
        ]);
        if (User::emailTakenByAnother($sanitized['email'])) {
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }
        $sanitized['profileImage'] = 'dist/img/avatar.png';
        $sanitized['password'] = Hash::make($sanitized['password']);

        try {
            $user = User::create($sanitized);
        } catch (QueryException $e) {
            // Uniqueness race: another request claimed the email first.
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }

        if ($request->hasFile('profileImage') && $request->profileImage != '') {
            $user->addMedia($request->profileImage)->toMediaCollection();
        }

        return redirect()->to('/admin/users')->with('success','User Added Successfully');
    }

    public function profileSettings()
    {
        $user = auth()->user();

        if (!$user) {
            return redirect()->route('login');
        }

        return view('admin.profile-settings', compact('user'));
    }

    public function updateProfileName(Request $request)
    {
        $user = auth()->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);
        $user->update($data);

        return back()->with('success', 'Name updated successfully.');
    }

    public function updateProfileEmail(Request $request)
    {
        $user = auth()->user();
        if (is_string($request->input('email'))) {
            $request->merge(['email' => User::normalizeEmail($request->input('email'))]);
        }
        // Changing the sign-in email requires the current password, like
        // the learner settings flow; a hijacked session alone must not
        // be able to move the account to an attacker address.
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', 'unique:users,email,' . $user->id],
            'current_password' => ['required', 'current_password:web'],
        ]);
        if (User::emailTakenByAnother($data['email'], $user->id)) {
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }

        if (User::normalizeEmail($user->email) !== $data['email']) {
            try {
                $user->forceFill(['email' => $data['email'], 'email_verified_at' => null])->save();
            } catch (QueryException $e) {
                throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
            }
        }

        return back()->with('success', 'Email address updated successfully.');
    }

    public function updateProfilePhone(Request $request)
    {
        $user = auth()->user();
        $data = $request->validate([
            'phoneNumber' => ['required', 'digits:10'],
        ]);
        if ($user->phoneNumber !== $data['phoneNumber']) {
            $user->phoneNumber = $data['phoneNumber'];
            $user->phone_verified_at = null;
            $user->phone_verification_code = null;
            $user->phone_verification_expires_at = null;
            $user->save();
        }

        return back()->with('success', 'Phone number updated successfully.');
    }

    public function updateProfilePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password:web'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $user = auth()->user();
        $user->forceFill([
            'password' => Hash::make($data['password']),
            'remember_token' => Str::random(60),
        ])->save();
        // Revoke API tokens; other web sessions are ended by
        // ValidateBrowserPassword seeing the changed password hash.
        // The current session stays signed in.
        $user->tokens()->delete();

        return back()->with('success', 'Password updated successfully.');
    }

    public function updateProfileImage(Request $request)
    {
        $data = $request->validate([
            'profileImage' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:'.AppSetting::imageLimitKb()],
        ]);

        $user = auth()->user();
        $user->clearMediaCollection();
        $user->addMedia($data['profileImage'])->toMediaCollection();

        return back()->with('success', 'Profile photo updated successfully.');
    }

    //show form to edit user to database
    public function editUser($id)
    {
        // Edit form carries the real name/email/phone: never for demo.
        abort_if(DemoPrivacy::isDemoAdmin(), 403, 'Demo admin accounts are read-only.');

        $edit = User::findOrFail($id);
        $currentUser = auth()->user();

        if (!$edit->canBeManagedBy($currentUser)) {
            abort(403, 'You are not allowed to edit this account.');
        }

        return view('admin.crud.users.editUser', compact('edit'));
    }

    //update user to database
    public function updateUser(Request $request, $id)
    {
        $currentUser = auth()->user();
        $user = User::findOrFail($id);

        if (!$user->canBeManagedBy($currentUser)) {
            abort(403, 'You are not allowed to edit this account.');
        }

        $allowedRoles = $currentUser->is_seed_admin
            ? 'in:User,PremiumUser,Admin'
            : 'in:User,PremiumUser';

        if (is_string($request->input('email'))) {
            $request->merge(['email' => User::normalizeEmail($request->input('email'))]);
        }

        $sanitized = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,' . $user->id],
            'phoneNumber' => 'required|digits:10',
            'role' => ['required', $allowedRoles],
        ]);
        if (User::emailTakenByAnother($sanitized['email'], $user->id)) {
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }

        if ($request->hasFile('profileImage') && $request->profileImage != '') {
            $user->clearMediaCollection();
            $user->addMedia($request->profileImage)->toMediaCollection();
        }

        // A changed email/phone is unverified until re-verified; the old
        // verification must not carry over to the new value.
        $emailChanged = User::normalizeEmail($user->email) !== $sanitized['email'];
        $phoneChanged = $user->phoneNumber !== $sanitized['phoneNumber'];
        $user->fill($sanitized);
        if ($emailChanged) {
            $user->forceFill(['email_verified_at' => null]);
        }
        if ($phoneChanged) {
            $user->forceFill([
                'phone_verified_at' => null,
                'phone_verification_code' => null,
                'phone_verification_expires_at' => null,
            ]);
        }
        try {
            $user->save();
        } catch (QueryException $e) {
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }

        return redirect()->to('/admin/users')->with('success','User Updated Successfully');
    }

    //delete user from database
    public function deleteUser($id)
    {
        $currentUser = auth()->user();
        $user = User::findOrFail($id);

        if (!$user->canBeManagedBy($currentUser)) {
            abort(403, 'You are not allowed to delete this account.');
        }

        // Records with restrict-on-delete foreign keys (payments are
        // financial history and must be kept) make a bare delete fail
        // with a 500. Refuse up front and point at suspension instead.
        $restrictReferences = [
            ['premium_payments', 'user_id', 'premium payments'],
            ['school_batches', 'instructor_id', 'school batches'],
            ['school_attendance', 'marked_by', 'attendance records'],
            ['school_lesson_feedback', 'instructor_id', 'lesson feedback'],
        ];
        $mustKeep = false;
        foreach ($restrictReferences as [$table, $column, $label]) {
            if (Schema::hasTable($table) && DB::table($table)->where($column, $user->id)->exists()) {
                $mustKeep = true;
            }
        }
        if ($mustKeep) {
            // Financial/teaching history stays, identity goes.
            DB::transaction(function () use ($user) {
                $record = User::lockForUpdate()->findOrFail($user->id);
                $record->tokens()->delete();
                if (Schema::hasTable('password_reset_tokens')) {
                    DB::table('password_reset_tokens')->where('email', $record->email)->delete();
                }
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $record->id)->delete();
                }
                if (Schema::hasTable('audit_logs')) {
                    foreach (DB::table('audit_logs')->where('subject_type', 'User')
                        ->where('subject_id', $record->id)->get() as $log) {
                        $scrub = function ($json) {
                            $values = json_decode($json ?? '[]', true) ?: [];
                            foreach (['name','email','phoneNumber','phone','address'] as $key) unset($values[$key]);
                            return json_encode($values);
                        };
                        DB::table('audit_logs')->where('id', $log->id)->update([
                            'subject_label' => 'Deleted user',
                            'old_values' => $scrub($log->old_values),
                            'new_values' => $scrub($log->new_values),
                        ]);
                    }
                }
                $record->forceFill([
                    'name' => 'Deleted user',
                    'email' => 'deleted-'.$record->id.'@invalid.example',
                    'phoneNumber' => null, 'password' => null,
                    'google_id' => null, 'mfa_secret' => null,
                    'mfa_recovery_codes' => null, 'is_active' => false,
                    'remember_token' => Str::random(60),
                ])->save();
            });
            try { $user->clearMediaCollection(); } catch (\Throwable $e) { report($e); }
            return redirect()->to('/admin/users')
                ->with('success', 'User anonymized. Financial records were kept without personal details.');
        }

        try {
            DB::transaction(function () use ($user) {
                $record = User::lockForUpdate()->findOrFail($user->id);
                // Non-cascading references cleaned up explicitly. Support
                // tickets are kept (the admin inbox shows them as
                // "Former user") and replying to one no longer notifies
                // the deleted account.
                $record->tokens()->delete();
                if (Schema::hasTable('password_reset_tokens')) {
                    DB::table('password_reset_tokens')->where('email', $record->email)->delete();
                }
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $record->id)->delete();
                }
                $record->delete();
            });
        } catch (QueryException $e) {
            // Any other restrict reference (e.g. lesson payments reached
            // through cascaded bookings): refuse cleanly, nothing was
            // partially deleted thanks to the transaction.
            report($e);

            return back()->with('error', 'This account has records that must be kept and cannot be deleted. Suspend the account instead.');
        }

        // Media files live outside the database transaction; clear them
        // only after the account row is gone.
        try {
            $user->clearMediaCollection();
        } catch (\Throwable $e) {
            report($e);
        }

        return redirect()->to('/admin/users')->with('success','User Deleted Successfully');
    }

    public function suspendUser(Request $request, $id)
    {
        $user = User::findOrFail($id);
        if (!$user->canBeManagedBy(auth()->user())) abort(403, 'You are not allowed to suspend this account.');

        $data = $request->validate(['suspension_reason' => ['nullable', 'string', 'max:500']]);
        $user->forceFill([
            'is_active' => false,
            'suspended_at' => now(),
            'suspension_reason' => $data['suspension_reason'] ?? null,
            // Rotating the remember token kills "remember me" cookies;
            // existing web sessions are ended on their next request by
            // the is_active checks in AuthenticateAdmin/LearnerSession.
            'remember_token' => Str::random(60),
        ])->save();
        $user->tokens()->delete();
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        return back()->with('success', 'Account suspended and active API sessions revoked.');
    }

    public function reactivateUser($id)
    {
        $user = User::findOrFail($id);
        if (!$user->canBeManagedBy(auth()->user())) abort(403, 'You are not allowed to reactivate this account.');
        $user->update(['is_active' => true, 'suspended_at' => null, 'suspension_reason' => null]);

        return back()->with('success', 'Account reactivated successfully.');
    }

    public function revokeUserTokens($id)
    {
        $user = User::findOrFail($id);
        if (!$user->canBeManagedBy(auth()->user())) abort(403, 'You are not allowed to revoke sessions for this account.');
        $user->tokens()->delete();

        return back()->with('success', 'All API sessions for this account were revoked.');
    }
}
