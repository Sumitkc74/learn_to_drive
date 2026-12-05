<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Emails are now stored trimmed and lowercased (User model mutator).
 * Lowercase existing rows to match. If case-variant duplicates exist
 * (two accounts whose emails differ only by case), abort instead of
 * guessing which account to keep: resolve them manually, then re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        $byNormalized = [];
        DB::table('users')->orderBy('id')->chunkById(500, function ($users) use (&$byNormalized) {
            foreach ($users as $user) {
                $byNormalized[mb_strtolower(trim($user->email))][] = $user->id;
            }
        });

        $duplicates = array_filter($byNormalized, fn ($ids) => count($ids) > 1);
        if ($duplicates !== []) {
            $summary = collect($duplicates)
                ->map(fn ($ids, $email) => $email.' (user ids '.implode(', ', $ids).')')
                ->implode('; ');
            throw new RuntimeException(
                'Cannot normalize user emails: case-variant duplicate accounts must be resolved manually first: '.$summary
            );
        }

        DB::table('users')->orderBy('id')->chunkById(500, function ($users) {
            foreach ($users as $user) {
                $normalized = mb_strtolower(trim($user->email));
                if ($normalized !== $user->email) {
                    DB::table('users')->where('id', $user->id)->update(['email' => $normalized]);
                }
            }
        });

        // Password reset tokens are keyed by email; align them too.
        // A mixed-case token whose normalized form already has a token
        // is dropped (that user simply requests a fresh link).
        if (Schema::hasTable('password_reset_tokens')) {
            foreach (DB::table('password_reset_tokens')->get() as $token) {
                $normalized = mb_strtolower(trim($token->email));
                if ($normalized === $token->email) {
                    continue;
                }
                if (DB::table('password_reset_tokens')->where('email', $normalized)->exists()) {
                    DB::table('password_reset_tokens')->where('email', $token->email)->delete();
                } else {
                    DB::table('password_reset_tokens')->where('email', $token->email)->update(['email' => $normalized]);
                }
            }
        }
    }

    public function down(): void
    {
        // Original casing cannot be restored; normalization is one-way.
    }
};
