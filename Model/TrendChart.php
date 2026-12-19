<?php
/**
 * DuoLabs_LeggerioReports
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioReports\Model;

/**
 * Geometry of the "score over time" chart (an SVG drawn by the template, no JavaScript).
 *
 * The vertical axis ends at 100 and starts at 50, or lower when a score is lower, so a real change is not blown up
 * by a cropped axis more than the default range already does.
 */
class TrendChart
{
    public const WIDTH = 740;
    public const HEIGHT = 240;
    public const LEFT = 44;
    public const RIGHT = 720;
    public const TOP = 20;
    public const BOTTOM = 200;
    public const GOOD_SCORE = 90;

    /**
     * Chart coordinates of the trend.
     *
     * @param array<int,array{day:string,round?:bool,before:float|null,after:float|null}> $trend Oldest first
     * @return array{
     *     min: int,
     *     ticks: array<int, array{value: int, y: float}>,
     *     goodY: float,
     *     before: array<int, array{x: float, y: float, value: float, day: string, round: bool}>,
     *     after: array<int, array{x: float, y: float, value: float, day: string, round: bool}>,
     *     firstDay: string|null,
     *     lastDay: string|null
     * }
     */
    public function layout(array $trend): array
    {
        $lowest = 50.0;
        foreach ($trend as $point) {
            foreach (['before', 'after'] as $series) {
                if ($point[$series] !== null) {
                    $lowest = min($lowest, (float)$point[$series]);
                }
            }
        }
        $min = max(0, (int)(floor($lowest / 10) * 10));
        $count = count($trend);
        $step = $count > 1 ? (self::RIGHT - self::LEFT) / ($count - 1) : 0.0;

        $series = ['before' => [], 'after' => []];
        foreach ($trend as $index => $point) {
            $x = $count > 1 ? self::LEFT + $step * $index : (self::LEFT + self::RIGHT) / 2;
            foreach (['before', 'after'] as $name) {
                if ($point[$name] !== null) {
                    $series[$name][] = [
                        'x' => round($x, 1),
                        'y' => $this->y((float)$point[$name], $min),
                        'value' => (float)$point[$name],
                        'day' => $point['day'],
                        'round' => (bool)($point['round'] ?? false),
                    ];
                }
            }
        }

        $ticks = [];
        foreach (array_unique([100, 75, 50, $min]) as $value) {
            if ($value >= $min) {
                $ticks[] = ['value' => (int)$value, 'y' => $this->y((float)$value, $min)];
            }
        }

        return [
            'min' => $min,
            'ticks' => $ticks,
            'goodY' => $this->y((float)self::GOOD_SCORE, $min),
            'before' => $series['before'],
            'after' => $series['after'],
            'firstDay' => $count > 0 ? $trend[0]['day'] : null,
            'lastDay' => $count > 0 ? $trend[$count - 1]['day'] : null,
        ];
    }

    /**
     * SVG polyline points of a series.
     *
     * @param array<int,array{x:float,y:float}> $points
     * @return string Value of an SVG polyline "points" attribute
     */
    public function polyline(array $points): string
    {
        return implode(' ', array_map(static fn (array $p): string => $p['x'] . ',' . $p['y'], $points));
    }

    /**
     * Y coordinate of a score.
     *
     * @param float $score
     * @param int $min
     * @return float
     */
    private function y(float $score, int $min): float
    {
        $score = max((float)$min, min(100.0, $score));

        return round(self::BOTTOM - ($score - $min) / (100 - $min) * (self::BOTTOM - self::TOP), 1);
    }
}
