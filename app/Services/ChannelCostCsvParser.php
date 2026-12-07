<?php

namespace App\Services;

use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * 解析上游渠道导出的消费明细 CSV，按 (API Key Name, Model) 聚合费用与时间范围。
 *
 * 流式逐行读取（fgetcsv），支持 UTF-8 / UTF-8 BOM 以及真实账单常见列：
 * Time, API Key Name, Model, Input Tokens, Output Tokens,
 * Cache Read Tokens, Cache Creation Tokens, Billed Cost, Original Cost。
 */
class ChannelCostCsvParser
{
    private const MAX_GROUPS = 500;

    /** @var array<string, array<int, string>> */
    private const HEADER_ALIASES = [
        'time' => ['time', 'created at', 'timestamp', 'date', '时间', '请求时间'],
        'api_key' => ['api key name', 'api key', 'token name', 'key name', '令牌名称', '密钥名称'],
        'model' => ['model', 'model name', '模型', '模型名称'],
        'billed_cost' => ['billed cost', 'actual cost', 'cost', 'amount', '消费金额', '实际费用', '实付金额', '金额'],
        'original_cost' => ['original cost', 'orig cost', '原价', '原始金额'],
        'input_tokens' => ['input tokens', 'prompt tokens', '输入 tokens'],
        'output_tokens' => ['output tokens', 'completion tokens', '输出 tokens'],
        'cache_read_tokens' => ['cache read tokens', 'cache tokens', '缓存读取 tokens'],
        'cache_creation_tokens' => ['cache creation tokens', 'cache write tokens', '缓存写入 tokens'],
    ];

    /**
     * @return array{
     *     file_name: string,
     *     headers: array<int, string>,
     *     row_count: int,
     *     skipped_rows: int,
     *     total_billed_cost: float,
     *     total_original_cost: float,
     *     has_original_cost: bool,
     *     min_time: ?string,
     *     max_time: ?string,
     *     suggested_window: array{
     *         start: string,
     *         end: string,
     *         start_input: string,
     *         end_input: string,
     *         days: int,
     *         label: string,
     *         source: string
     *     },
     *     api_keys: array<int, array{name: string, row_count: int, billed_cost: float}>,
     *     groups: array<int, array{
     *         api_key: string,
     *         csv_model: string,
     *         row_count: int,
     *         billed_cost: float,
     *         original_cost: float,
     *         upstream_tokens: int,
     *         min_time: ?string,
     *         max_time: ?string
     *     }>
     * }
     */
    public function parse(string $filePath, ?string $originalFilename = null): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new InvalidArgumentException('无法读取上传的 CSV 文件。');
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException('无法打开上传的 CSV 文件。');
        }

        try {
            $rawHeaders = fgetcsv($handle);
            if ($rawHeaders === false || $rawHeaders === [null]) {
                throw new InvalidArgumentException('CSV 文件为空或缺少表头行。');
            }

            $headers = [];
            foreach ($rawHeaders as $idx => $cell) {
                $text = (string) $cell;
                if ($idx === 0) {
                    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
                }
                $headers[$idx] = trim($text);
            }

            $columnMap = $this->mapColumns($headers);
            if (!isset($columnMap['model']) || !isset($columnMap['billed_cost'])) {
                $missing = [];
                if (!isset($columnMap['model'])) {
                    $missing[] = 'Model（模型）';
                }
                if (!isset($columnMap['billed_cost'])) {
                    $missing[] = 'Billed Cost（消费金额）';
                }
                throw new InvalidArgumentException(
                    'CSV 缺少必要列：' . implode('、', $missing) . '。请确认上传的是上游导出的消费明细 CSV。'
                );
            }

            $tzName = (string) config('app.timezone', 'Asia/Shanghai');
            $tz = new DateTimeZone($tzName);

            $rowCount = 0;
            $skippedRows = 0;
            $totalBilled = 0.0;
            $totalOriginal = 0.0;
            $minTs = null;
            $maxTs = null;
            $groups = [];
            $apiKeys = [];

            $modelCol = $columnMap['model'];
            $billedCol = $columnMap['billed_cost'];
            $origCol = $columnMap['original_cost'] ?? null;
            $timeCol = $columnMap['time'] ?? null;
            $keyCol = $columnMap['api_key'] ?? null;
            $inCol = $columnMap['input_tokens'] ?? null;
            $outCol = $columnMap['output_tokens'] ?? null;
            $cacheReadCol = $columnMap['cache_read_tokens'] ?? null;
            $cacheCreateCol = $columnMap['cache_creation_tokens'] ?? null;

            while (($row = fgetcsv($handle)) !== false) {
                if ($row === [null] || (count($row) === 1 && trim((string) $row[0]) === '')) {
                    continue;
                }

                $model = isset($row[$modelCol]) ? trim((string) $row[$modelCol]) : '';
                if ($model === '') {
                    $skippedRows++;
                    continue;
                }

                $billed = $this->parseAmount($row[$billedCol] ?? null);
                if ($billed === null) {
                    $skippedRows++;
                    continue;
                }

                $orig = $origCol !== null ? ($this->parseAmount($row[$origCol] ?? null) ?? 0.0) : 0.0;
                $apiKey = $keyCol !== null && isset($row[$keyCol]) ? trim((string) $row[$keyCol]) : '';

                $ts = null;
                if ($timeCol !== null && isset($row[$timeCol])) {
                    $ts = $this->parseTimestamp((string) $row[$timeCol], $tz);
                    if ($ts !== null) {
                        if ($minTs === null || $ts < $minTs) {
                            $minTs = $ts;
                        }
                        if ($maxTs === null || $ts > $maxTs) {
                            $maxTs = $ts;
                        }
                    }
                }

                $tokens = 0;
                if ($inCol !== null) {
                    $tokens += $this->parseNonNegativeInt($row[$inCol] ?? null);
                }
                if ($outCol !== null) {
                    $tokens += $this->parseNonNegativeInt($row[$outCol] ?? null);
                }
                if ($cacheReadCol !== null) {
                    $tokens += $this->parseNonNegativeInt($row[$cacheReadCol] ?? null);
                }
                if ($cacheCreateCol !== null) {
                    $tokens += $this->parseNonNegativeInt($row[$cacheCreateCol] ?? null);
                }

                $groupKey = $apiKey . "\0" . $model;
                if (!isset($groups[$groupKey])) {
                    if (count($groups) >= self::MAX_GROUPS) {
                        throw new InvalidArgumentException('CSV 中的模型分组数量超过上限（' . self::MAX_GROUPS . '），请先筛选后再上传。');
                    }
                    $groups[$groupKey] = [
                        'api_key' => $apiKey,
                        'csv_model' => $model,
                        'row_count' => 0,
                        'billed_cost' => 0.0,
                        'original_cost' => 0.0,
                        'upstream_tokens' => 0,
                        'min_ts' => null,
                        'max_ts' => null,
                    ];
                }

                $groups[$groupKey]['row_count']++;
                $groups[$groupKey]['billed_cost'] += $billed;
                $groups[$groupKey]['original_cost'] += $orig;
                $groups[$groupKey]['upstream_tokens'] += $tokens;
                if ($ts !== null) {
                    if ($groups[$groupKey]['min_ts'] === null || $ts < $groups[$groupKey]['min_ts']) {
                        $groups[$groupKey]['min_ts'] = $ts;
                    }
                    if ($groups[$groupKey]['max_ts'] === null || $ts > $groups[$groupKey]['max_ts']) {
                        $groups[$groupKey]['max_ts'] = $ts;
                    }
                }

                if ($apiKey !== '') {
                    if (!isset($apiKeys[$apiKey])) {
                        $apiKeys[$apiKey] = [
                            'name' => $apiKey,
                            'row_count' => 0,
                            'billed_cost' => 0.0,
                        ];
                    }
                    $apiKeys[$apiKey]['row_count']++;
                    $apiKeys[$apiKey]['billed_cost'] += $billed;
                }

                $rowCount++;
                $totalBilled += $billed;
                $totalOriginal += $orig;
            }
        } finally {
            fclose($handle);
        }

        if ($rowCount === 0) {
            throw new InvalidArgumentException('CSV 中未解析到有效的消费明细行。');
        }

        $formattedGroups = [];
        foreach ($groups as $g) {
            $formattedGroups[] = [
                'api_key' => $g['api_key'],
                'csv_model' => $g['csv_model'],
                'row_count' => $g['row_count'],
                'billed_cost' => round($g['billed_cost'], 6),
                'original_cost' => round($g['original_cost'], 6),
                'upstream_tokens' => $g['upstream_tokens'],
                'min_time' => $g['min_ts'] !== null
                    ? Carbon::createFromTimestamp($g['min_ts'], $tzName)->format('Y-m-d H:i:s')
                    : null,
                'max_time' => $g['max_ts'] !== null
                    ? Carbon::createFromTimestamp($g['max_ts'], $tzName)->format('Y-m-d H:i:s')
                    : null,
            ];
        }
        usort($formattedGroups, function (array $a, array $b): int {
            if ($a['billed_cost'] !== $b['billed_cost']) {
                return $b['billed_cost'] <=> $a['billed_cost'];
            }

            return strcmp($a['csv_model'], $b['csv_model']);
        });

        $formattedKeys = array_values(array_map(fn (array $item) => [
            'name' => $item['name'],
            'row_count' => $item['row_count'],
            'billed_cost' => round($item['billed_cost'], 4),
        ], $apiKeys));
        usort($formattedKeys, fn (array $a, array $b) => $b['billed_cost'] <=> $a['billed_cost']);

        $fileName = $originalFilename !== null && trim($originalFilename) !== ''
            ? basename(trim($originalFilename))
            : basename($filePath);

        $suggestedWindow = $this->resolveSuggestedWindow($minTs, $maxTs, $fileName, $tzName);

        return [
            'file_name' => $fileName,
            'headers' => $headers,
            'row_count' => $rowCount,
            'skipped_rows' => $skippedRows,
            'total_billed_cost' => round($totalBilled, 4),
            'total_original_cost' => round($totalOriginal, 4),
            'has_original_cost' => $origCol !== null,
            'min_time' => $minTs !== null ? Carbon::createFromTimestamp($minTs, $tzName)->format('Y-m-d H:i:s') : null,
            'max_time' => $maxTs !== null ? Carbon::createFromTimestamp($maxTs, $tzName)->format('Y-m-d H:i:s') : null,
            'suggested_window' => $suggestedWindow,
            'api_keys' => $formattedKeys,
            'groups' => $formattedGroups,
        ];
    }

    /**
     * @param  array<int, string>  $headers
     * @return array<string, int>
     */
    private function mapColumns(array $headers): array
    {
        $normalizedHeaders = [];
        foreach ($headers as $idx => $header) {
            $normalizedHeaders[$idx] = $this->normalizeHeader($header);
        }

        $map = [];
        foreach (self::HEADER_ALIASES as $canonical => $aliases) {
            foreach ($aliases as $alias) {
                $target = $this->normalizeHeader($alias);
                foreach ($normalizedHeaders as $idx => $norm) {
                    if ($norm === $target) {
                        $map[$canonical] = $idx;
                        break 2;
                    }
                }
            }
        }

        return $map;
    }

    private function normalizeHeader(string $header): string
    {
        $lower = strtolower(trim($header));
        $replaced = preg_replace('/[_\-\s]+/', ' ', $lower);

        return trim($replaced ?? $lower);
    }

    private function parseAmount($raw): ?float
    {
        if ($raw === null) {
            return null;
        }
        $clean = str_replace(['$', ',', ' '], '', trim((string) $raw));
        if ($clean === '' || !is_numeric($clean)) {
            return null;
        }
        $value = (float) $clean;
        if (!is_finite($value) || $value < 0) {
            return null;
        }

        return $value;
    }

    private function parseNonNegativeInt($raw): int
    {
        if ($raw === null) {
            return 0;
        }
        $clean = str_replace([',', ' '], '', trim((string) $raw));
        if ($clean === '' || !is_numeric($clean)) {
            return 0;
        }

        return max(0, (int) round((float) $clean));
    }

    private function parseTimestamp(string $raw, DateTimeZone $defaultTz): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (ctype_digit($trimmed)) {
            $num = (int) $trimmed;
            if ($num > 1000000000000) {
                $num = (int) floor($num / 1000);
            }

            return $num > 0 ? $num : null;
        }

        try {
            $dt = new DateTimeImmutable($trimmed, $defaultTz);

            return $dt->getTimestamp();
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @return array{
     *     start: string,
     *     end: string,
     *     start_input: string,
     *     end_input: string,
     *     days: int,
     *     label: string,
     *     source: string
     * }
     */
    private function resolveSuggestedWindow(?int $minTs, ?int $maxTs, string $fileName, string $tzName): array
    {
        if ($minTs !== null && $maxTs !== null) {
            $start = Carbon::createFromTimestamp($minTs, $tzName)->startOfMinute();
            $end = Carbon::createFromTimestamp($maxTs, $tzName)->startOfMinute()->addMinute();
            $source = 'csv_rows';
        } elseif (preg_match('/(\d{4}-\d{2}-\d{2})_to_(\d{4}-\d{2}-\d{2})/', $fileName, $matches) === 1) {
            $parsedStart = Carbon::createFromFormat('!Y-m-d', $matches[1], $tzName);
            $parsedEnd = Carbon::createFromFormat('!Y-m-d', $matches[2], $tzName);
            if ($parsedStart && $parsedEnd && $parsedEnd->gte($parsedStart)) {
                $start = $parsedStart;
                $end = $parsedEnd->copy()->addDay();
                $source = 'filename';
            } else {
                $end = Carbon::now($tzName)->startOfMinute()->addMinute();
                $start = $end->copy()->subDays(7);
                $source = 'fallback';
            }
        } else {
            $end = Carbon::now($tzName)->startOfMinute()->addMinute();
            $start = $end->copy()->subDays(7);
            $source = 'fallback';
        }

        $days = max(1, (int) ceil($start->diffInSeconds($end) / 86400));

        return [
            'start' => $start->format('Y-m-d H:i:s'),
            'end' => $end->format('Y-m-d H:i:s'),
            'start_input' => $start->format('Y-m-d\TH:i'),
            'end_input' => $end->format('Y-m-d\TH:i'),
            'days' => $days,
            'label' => $start->format('Y-m-d H:i') . ' ~ ' . $end->format('Y-m-d H:i'),
            'source' => $source,
        ];
    }
}
