<?php
namespace App\Support;
use Illuminate\Support\Facades\DB;

/**
 * Shared bulk-delete for admin lists (finding 14): one transaction,
 * already-deleted/missing ids are skipped and reported instead of
 * aborting the batch halfway with a wrong success count.
 */
class BulkDelete
{
    /** @return array{deleted:int, missing:array<int,int>} */
    public static function run(string $modelClass, array $ids): array
    {
        return DB::transaction(function () use ($modelClass, $ids) {
            $deleted = 0;
            $missing = [];
            foreach ($ids as $id) {
                $record = $modelClass::find($id);
                if (!$record) {
                    $missing[] = (int) $id;
                    continue;
                }
                $record->delete();
                $deleted++;
            }
            return ['deleted' => $deleted, 'missing' => $missing];
        });
    }

    /** Append a skipped-count note to a bulk-delete success message. */
    public static function message(string $message, array $missing): string
    {
        if ($missing === []) return $message;
        return $message.' '.trans_choice(
            ':count selected record was already deleted and was skipped.|:count selected records were already deleted and were skipped.',
            count($missing), ['count' => count($missing)]);
    }
}
