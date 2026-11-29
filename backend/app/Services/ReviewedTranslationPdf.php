<?php
namespace App\Services;
use App\Models\PdfTranslation;
use App\Support\LearningContentStorage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
class ReviewedTranslationPdf {
    public function generate(PdfTranslation $run): array {
        $disk = LearningContentStorage::disk();
        if (! $disk) {
            throw new RuntimeException(LearningContentStorage::UNAVAILABLE_MESSAGE);
        }
        // Chromium prints to a real local path, so the build happens in
        // a local scratch directory; only the finished PDF is stored
        // on the (remote) disk.
        $folder = app(LocalPdfTools::class)->stagingRoot().DIRECTORY_SEPARATOR.'translation-'.Str::uuid();
        mkdir($folder, 0700, true);
        $html = '<!doctype html><meta charset="utf-8"><style>@page{size:A4;margin:16mm}body{font-family:"Nirmala UI","Noto Sans Devanagari",sans-serif;font-size:12pt}section{break-before:page}pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit}img{max-width:100%;max-height:245mm}</style><h1>Reviewed translation</h1><p>'.e($run->resource->title).'</p><p>This is an admin-reviewed translation, not an official translated edition. Original pages are included for comparison.</p>';
        foreach ($run->pages as $page) {
            $preview = app(LocalPdfTools::class)->preview($run->resource, $page->page);
            try {
                $previewBytes = $disk->get($preview);
            } catch (\Throwable) {
                throw new RuntimeException(LearningContentStorage::UNAVAILABLE_MESSAGE);
            }
            $html .= '<section><h2>Original page '.$page->page.'</h2><img src="data:image/png;base64,'.base64_encode($previewBytes).'"></section>';
            $html .= '<section><h2>Reviewed translation — source page '.$page->page.'</h2><pre>'.e($page->translated_text).'</pre></section>';
        }
        file_put_contents($folder.'/document.html', $html);
        $output = $folder.'/document.pdf';
        $process = new Process([config('pdf-translation.browser'), '--headless', '--disable-gpu', '--no-pdf-header-footer',
            '--user-data-dir='.$folder.'/browser', '--print-to-pdf='.$output,
            'file:///'.str_replace(['\\', ' '], ['/', '%20'], $folder.'/document.html')]);
        $process->setTimeout(120);
        try {
            $process->mustRun();
            if (!is_file($output) || (new \finfo(FILEINFO_MIME_TYPE))->file($output) !== 'application/pdf') throw new \RuntimeException('PDF generation failed.');
            if (filesize($output) > \App\Models\AppSetting::documentLimitKb() * 1024) throw new \RuntimeException('Generated PDF exceeds the document upload limit.');
            $path = 'translated-'.Str::uuid().'.pdf';
            try {
                $disk->put($path, file_get_contents($output));
            } catch (\Throwable) {
                throw new RuntimeException(LearningContentStorage::UNAVAILABLE_MESSAGE);
            }
            return ['file_path' => $path, 'file_hash' => hash_file('sha256', $output), 'file_size' => filesize($output), 'mime_type' => 'application/pdf', 'downloaded_at' => now()];
        } finally {
            // Chromium may briefly retain profile locks on Windows. Do not mask
            // generation errors or discard a successful PDF because of cleanup.
            try { \Illuminate\Support\Facades\File::deleteDirectory($folder); } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Translation browser temporary directory needs cleanup.', ['directory' => $folder]);
            }
        }
    }
}
