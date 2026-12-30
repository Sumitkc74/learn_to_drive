<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class NoticeController extends Controller
{
    public function index(Request $request){
        try {
            $page = Notice::visibleToLearners()->with('governmentImport')
                ->when($request->query('office'), fn ($q, $office) => $q->where('transport_office', $office))
                ->when($request->query('district'), fn ($q, $district) => $q->where('district', $district))
                ->orderByDisplayDate()->orderByDesc('id')
                ->paginate(min(100, max(1, (int) $request->query('per_page', 50))));
            $notices = $page->getCollection()->map(function($notice) {
                return [
                    'id' => $notice->id,
                    'title' => $notice->title,
                    'description' => $notice->description,
                    'nepaliTitle' => $notice->nepaliTitle,
                    'nepaliDescription' => $notice->nepaliDescription,
                    'link' => $notice->link,
                    'publish_at' => $notice->publish_at?->copy()->setTimezone('Asia/Kathmandu')->toIso8601String(),
                    'expires_at' => $notice->expires_at?->copy()->setTimezone('Asia/Kathmandu')->toIso8601String(),
                    'transport_office' => $notice->transport_office,
                    'district' => $notice->district,
                    // Original government publication date vs the date
                    // imported here; null when not recorded/imported.
                    // display_date is that original date for imported
                    // notices (null when unknown — never the import,
                    // publish or created date) and an announcement's
                    // own publish date. publish_at is only when this
                    // site publishes it, not a guessed original date.
                    'original_published_at' => $notice->originalPublishedAt()?->copy()->setTimezone('Asia/Kathmandu')->toIso8601String(),
                    'display_date' => $notice->displayDate()?->copy()->setTimezone('Asia/Kathmandu')->toIso8601String(),
                    'is_announcement' => $notice->isAnnouncement(),
                    'original_date_unknown' => $notice->hasUnknownOriginalDate(),
                    'imported_at' => $notice->importedAt()?->copy()->setTimezone('Asia/Kathmandu')->toIso8601String(),
                    'source_name' => $notice->source_name,
                    'source_url' => $notice->source_url,
                    'updated_at' => Carbon::parse($notice->updated_at)->setTimezone('Asia/Kathmandu')->toIso8601String(),
                    'timezone' => 'Asia/Kathmandu'
                ];
            });

            return response()->json([
                'status' => true,
                'data' => ['notices' => $notices,
                    'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]
            ], 200);
        } catch (\Exception $e) {
            report($e); return $this->sendError(__('Something went wrong while loading this. Please try again in a moment.'), [], 500);
        }
    }

}
