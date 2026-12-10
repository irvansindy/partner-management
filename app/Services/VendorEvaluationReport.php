<?php

namespace App\Services;

class VendorEvaluationReport
{
    public function build(array $criteria, iterable $reviews, ?array $policy, string $status): array
    {
        $reviews = collect($reviews);
        $parameters = [];
        $total = $weight = 0;
        $complete = true;
        foreach ($criteria as $index => $criterion) {
            $assigned = $reviews->filter(fn ($review) => ($review->criteria_stage ?? $review->stage) === $criterion['stage']);
            $answers = $assigned->map(function ($review) use ($index) {
                $values = json_decode($review->answers ?? '[]', true);
                return ['name' => $review->name ?? '', 'value' => $values[$index] ?? null, 'decision' => $review->decision];
            })->values()->all();
            $scores = [];
            foreach ($answers as $answer) {
                $score = $this->score($criterion, $answer['value']);
                if ($score !== null) $scores[] = $score;
            }
            $average = count($scores) ? array_sum($scores) / count($scores) : null;
            if ($criterion['type'] !== 'narrative') {
                $parameterWeight = (float) ($criterion['weight'] ?? 0);
                if (!$assigned->count() || count($scores) !== $assigned->count() || $parameterWeight <= 0) $complete = false;
                if ($average !== null && $parameterWeight > 0) {
                    $total += $average * $parameterWeight;
                    $weight += $parameterWeight;
                }
            }
            $parameters[] = ['criterion' => $criterion, 'answers' => $answers, 'score' => $average === null ? null : round($average, 2)];
        }
        $score = $complete && $weight > 0 && $policy ? round($total / $weight, 2) : null;
        $category = $score === null ? null : ($score >= $policy['excellent'] ? 'excellent' : ($score >= $policy['good'] ? 'good' : ($score >= $policy['fair'] ? 'fair' : 'improve')));
        $final = $status === 'approved' && $reviews->isNotEmpty() && $reviews->every(fn ($review) => $review->decision === 'approved');
        return ['parameters' => $parameters, 'score' => $score, 'category' => $category, 'final' => $final, 'rankable' => $final && $score !== null];
    }

    public function score(array $criterion, $actual): ?float
    {
        if (!is_numeric($actual) || $actual < 0 || $criterion['type'] === 'narrative') return null;
        if ($criterion['type'] === 'rating') return $actual >= 1 && $actual <= 5 ? (float) $actual * 20 : null;
        $target = $criterion['score_target'] ?? null;
        $direction = $criterion['direction'] ?? null;
        if (!is_numeric($target) || $target <= 0 || !in_array($direction, ['higher', 'lower'], true)) return null;
        return round(min(100, $direction === 'higher' ? $actual / $target * 100 : ($actual == 0 ? 100 : $target / $actual * 100)), 2);
    }
}
