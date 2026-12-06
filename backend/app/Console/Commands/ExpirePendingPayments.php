<?php
namespace App\Console\Commands;
use App\Services\PaymentExpiry;
use Illuminate\Console\Command;
class ExpirePendingPayments extends Command {
    protected $signature = 'payments:expire-pending';
    protected $description = 'Expire stale pending Premium and school lesson payments (gateway payments are verified first)';
    public function handle(PaymentExpiry $expiry): int {
        $premium = $expiry->expireStalePremium();
        $school = $expiry->expireStaleSchool();
        $this->info('Expired: '.$premium.' Premium payments, '.$school.' school lesson payments.');
        return self::SUCCESS;
    }
}
