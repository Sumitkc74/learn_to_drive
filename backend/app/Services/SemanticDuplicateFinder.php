<?php
namespace App\Services;

/**
 * Near-duplicate detection for question text using TF-IDF cosine
 * similarity over normalized tokens. This is a lexical similarity
 * signal (shared rare words), NOT an embedding model and NOT proof
 * two questions test the same thing: pairs above the threshold are
 * candidates for a human to judge. Exact-duplicate handling already
 * exists in questions:validate / the official-pool seeder; this
 * finds reworded pairs those checks miss.
 */
class SemanticDuplicateFinder
{
    private const STOP = ['a','an','the','is','are','was','were','do','does','did','what','which','when','where','why','how','who','whom','should','would','can','could','must','may','will','shall','of','to','in','on','at','for','with','and','or','if','you','your','it','its','this','that','be','by','from','as','while','before','after','during'];

    /** @param array<int,array{id:string,text:string,group?:string}> $rows */
    public function pairs(array $rows, float $threshold = 0.72): array
    {
        $docs = [];
        $df = [];
        foreach ($rows as $row) {
            $tokens = $this->tokens($row['text']);
            $docs[] = $row + ['tokens' => $tokens];
            foreach (array_unique($tokens) as $token) {
                $df[$token] = ($df[$token] ?? 0) + 1;
            }
        }
        $n = max(1, count($docs));
        foreach ($docs as &$doc) {
            $vector = [];
            foreach (array_count_values($doc['tokens']) as $token => $count) {
                $vector[$token] = $count * (log(($n + 1) / (($df[$token] ?? 0) + 1)) + 1);
            }
            $doc['vector'] = $vector;
            $doc['norm'] = sqrt(array_sum(array_map(fn ($v) => $v * $v, $vector))) ?: 1.0;
        }
        unset($doc);

        // Inverted index: only compare pairs sharing a rare-ish token,
        // so the 1,000-question pool stays fast without embeddings.
        $postings = [];
        foreach ($docs as $i => $doc) {
            foreach (array_keys($doc['vector']) as $token) {
                if (($df[$token] ?? 0) <= max(20, (int) ($n * 0.05))) {
                    $postings[$token][] = $i;
                }
            }
        }
        $candidatePairs = [];
        foreach ($postings as $indexes) {
            foreach ($indexes as $i) {
                foreach ($indexes as $j) {
                    if ($i < $j) {
                        $candidatePairs["$i:$j"] = [$i, $j];
                    }
                }
            }
        }

        $pairs = [];
        foreach ($candidatePairs as [$i, $j]) {
            $a = $docs[$i];
            $b = $docs[$j];
            $dot = 0.0;
            $shared = [];
            foreach ($a['vector'] as $token => $weight) {
                if (isset($b['vector'][$token])) {
                    $dot += $weight * $b['vector'][$token];
                    $shared[] = $token;
                }
            }
            $score = $dot / ($a['norm'] * $b['norm']);
            if ($score >= $threshold) {
                $pairs[] = [
                    'a' => $a['id'], 'b' => $b['id'],
                    'group_a' => $a['group'] ?? null, 'group_b' => $b['group'] ?? null,
                    'similarity' => round($score, 3),
                    'shared_terms' => array_slice($shared, 0, 12),
                    'text_a' => $a['text'], 'text_b' => $b['text'],
                ];
            }
        }
        usort($pairs, fn ($x, $y) => $y['similarity'] <=> $x['similarity']);
        return $pairs;
    }

    public function tokens(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_filter($words,
            fn ($w) => mb_strlen($w) > 2 && ! in_array($w, self::STOP, true)));
    }
}
