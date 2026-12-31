<?php

declare(strict_types=1);

namespace ControleOnline\Gateway;

/** Finds operations by everyday words, Portuguese or English, without accents or plurals getting in the way. */
final class OperationSearch
{
    private const WEIGHTS = ['resource' => 6, 'keywords' => 5, 'path' => 3, 'description' => 2, 'area' => 1];
    private const IGNORED = [
        'a', 'o', 'as', 'os', 'de', 'da', 'do', 'das', 'dos', 'e', 'em', 'no', 'na', 'um', 'uma', 'para', 'por', 'com', 'que',
        'the', 'of', 'to', 'in', 'and', 'for', 'by', 'my', 'meu', 'minha', 'meus', 'minhas', 'list', 'listar', 'get', 'ver', 'all', 'todos',
    ];

    /**
     * @param list<array<string, mixed>> $operations
     * @return list<array<string, mixed>> best first; operations matching more of the words come before
     */
    public static function find(array $operations, string $query): array
    {
        $words = self::words($query);
        if ($words === []) {
            return $operations;
        }

        $ranked = [];
        foreach ($operations as $index => $operation) {
            $score = 0;
            $matched = 0;
            foreach ($words as $word) {
                $best = 0;
                foreach (self::WEIGHTS as $field => $weight) {
                    foreach (self::words((string) ($operation[$field] ?? '')) as $candidate) {
                        $best = max($best, $candidate === $word ? $weight * 2 : (self::similar($candidate, $word) ? $weight : 0));
                    }
                }
                $score += $best;
                $matched += $best > 0 ? 1 : 0;
            }
            if ($matched > 0) {
                // Between equals, the main record (Order) comes before its details (OrderInvoiceTax), listings first.
                $ranked[] = [$matched, $score, -count(self::words((string) $operation['resource'])), (int) ($operation['collection'] ?? false), -$index, $operation];
            }
        }
        usort($ranked, static fn (array $a, array $b): int => array_slice($b, 0, 5) <=> array_slice($a, 0, 5));

        return array_column($ranked, 5);
    }

    private static function similar(string $candidate, string $word): bool
    {
        return min(strlen($candidate), strlen($word)) >= 4 && (str_starts_with($candidate, $word) || str_starts_with($word, $candidate));
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        $text = (string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $text);
        $text = strtr(mb_strtolower($text), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c',
        ]);
        $words = [];
        foreach (preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (!in_array($word, self::IGNORED, true)) {
                $words[] = self::singular($word);
            }
        }

        return array_values(array_unique($words));
    }

    private static function singular(string $word): string
    {
        return match (true) {
            strlen($word) < 4 => $word,
            str_ends_with($word, 'oes') || str_ends_with($word, 'aes') => substr($word, 0, -3) . 'ao',
            str_ends_with($word, 'ies') => substr($word, 0, -3) . 'y',
            str_ends_with($word, 'ss') || str_ends_with($word, 'us') => $word,
            str_ends_with($word, 's') => substr($word, 0, -1),
            default => $word,
        };
    }
}
