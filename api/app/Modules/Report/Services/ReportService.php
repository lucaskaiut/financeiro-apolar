<?php

namespace App\Modules\Report\Services;

use App\Modules\Account\Enums\AccountStatus;
use App\Modules\Account\Enums\AccountType;
use App\Modules\Account\Models\FinancialAccount;
use App\Modules\Account\Models\Settlement;
use App\Modules\Account\Support\ClassificationSlices;
use App\Modules\CashFlow\Services\CashFlowService;
use App\Modules\Category\Enums\CategoryType;
use App\Modules\Category\Models\Category;
use App\Modules\BankAccount\Models\BankAccount;
use App\Modules\CostCenter\Models\CostCenter;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ReportService
{
    public function __construct(private readonly CashFlowService $cashFlow) {}

    /**
     * Relatório diário (RF023).
     *
     * @return array<string, mixed>
     */
    public function daily(?string $date = null, ?string $bankAccountId = null, ?string $costCenterId = null): array
    {
        $allTime = $date === null || $date === '';
        $date = $allTime ? null : Carbon::parse($date);

        $settlements = Settlement::query()
            ->countingFinancially()
            ->forBankAccount($bankAccountId)
            ->forCostCenter($costCenterId)
            ->with(['account' => fn ($q) => $q->with(ClassificationSlices::withAccount())])
            ->when(! $allTime, fn ($q) => $q->whereDate('settled_at', $date->toDateString()))
            ->orderBy('settled_at')
            ->get();

        $payments = [];
        $receipts = [];
        $groupsMap = [];
        $totalPaid = 0.0;
        $totalReceived = 0.0;

        foreach ($settlements as $settlement) {
            $account = $settlement->account;

            if ($account === null) {
                continue;
            }

            foreach (ClassificationSlices::forAmount($account, (float) $settlement->value) as $slice) {
                if (! $this->sliceMatchesCostCenter($slice, $costCenterId)) {
                    continue;
                }

                $costCenter = $this->defaultCostCenterLabel($slice['cost_center_name']);

                if (! isset($groupsMap[$costCenter])) {
                    $groupsMap[$costCenter] = [
                        'bank_account' => $costCenter,
                        'payments' => [],
                        'receipts' => [],
                        'total_paid' => 0.0,
                        'total_received' => 0.0,
                        'balance' => 0.0,
                    ];
                }

                $entry = [
                    'description' => $account->description,
                    'bank_account' => $slice['cost_center_name'],
                    'category' => $slice['category_name'],
                    'value' => $slice['value'],
                ];

                if ($account->type === AccountType::Receivable) {
                    $totalReceived += $slice['value'];
                    $receipts[] = $entry;
                    $groupsMap[$costCenter]['receipts'][] = $entry;
                    $groupsMap[$costCenter]['total_received'] += $slice['value'];
                } else {
                    $totalPaid += $slice['value'];
                    $payments[] = $entry;
                    $groupsMap[$costCenter]['payments'][] = $entry;
                    $groupsMap[$costCenter]['total_paid'] += $slice['value'];
                }
            }
        }

        $groups = $this->finalizeDailyGroups($groupsMap);

        return [
            'date' => $allTime ? null : $date->toDateString(),
            'payments' => $payments,
            'receipts' => $receipts,
            'groups' => $groups,
            'total_paid' => round($totalPaid, 2),
            'total_received' => round($totalReceived, 2),
            'balance' => round($totalReceived - $totalPaid, 2),
        ];
    }

    /**
     * Relatório semanal (RF024).
     *
     * @return array<string, mixed>
     */
    public function weekly(?string $from = null, ?string $to = null, ?string $bankAccountId = null, ?string $costCenterId = null): array
    {
        $allTime = ($from === null || $from === '') && ($to === null || $to === '');
        $from = $allTime ? null : ($from ? Carbon::parse($from)->startOfDay() : now()->startOfWeek());
        $to = $allTime ? null : ($to ? Carbon::parse($to)->endOfDay() : now()->endOfWeek());

        $settlements = Settlement::query()
            ->countingFinancially()
            ->forBankAccount($bankAccountId)
            ->forCostCenter($costCenterId)
            ->with(['account' => fn ($q) => $q->with(ClassificationSlices::withAccount())])
            ->when(! $allTime, fn ($q) => $q
                ->whereDate('settled_at', '>=', $from->toDateString())
                ->whereDate('settled_at', '<=', $to->toDateString()))
            ->get();

        $totalPaid = 0.0;
        $totalReceived = 0.0;
        $groupsMap = [];

        foreach ($settlements as $settlement) {
            $account = $settlement->account;

            if ($account === null) {
                continue;
            }

            foreach (ClassificationSlices::forAmount($account, (float) $settlement->value) as $slice) {
                if (! $this->sliceMatchesCostCenter($slice, $costCenterId)) {
                    continue;
                }

                $costCenter = $this->defaultCostCenterLabel($slice['cost_center_name']);

                if (! isset($groupsMap[$costCenter])) {
                    $groupsMap[$costCenter] = [
                        'bank_account' => $costCenter,
                        'total_paid' => 0.0,
                        'total_received' => 0.0,
                        'net_balance' => 0.0,
                    ];
                }

                $isReceivable = $account->type === AccountType::Receivable;

                if ($isReceivable) {
                    $totalReceived += $slice['value'];
                    $groupsMap[$costCenter]['total_received'] += $slice['value'];
                } else {
                    $totalPaid += $slice['value'];
                    $groupsMap[$costCenter]['total_paid'] += $slice['value'];
                }
            }
        }

        $groups = $this->finalizeWeeklyGroups($groupsMap);

        if ($allTime) {
            [$from, $to] = $this->resolveSettledRange($settlements, fn () => now()->startOfWeek(), fn () => now()->endOfWeek());
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'groups' => $groups,
            'total_paid' => round($totalPaid, 2),
            'total_received' => round($totalReceived, 2),
            'net_balance' => round($totalReceived - $totalPaid, 2),
        ];
    }

    /**
     * Relatório de provisão (RF025) — matriz por centro de custo e dia.
     *
     * @return array<string, mixed>
     */
    public function provision(?string $from = null, ?string $to = null, int $days = 30, ?string $bankAccountId = null, ?string $costCenterId = null): array
    {
        $allTime = ($from === null || $from === '') && ($to === null || $to === '');

        if ($allTime) {
            $rawRows = $this->provisionRawRows(null, null, $bankAccountId, $costCenterId);
            [$fromDate, $toDate] = $this->resolveProvisionAllTimePeriod($rawRows, $days);
        } else {
            [$fromDate, $toDate] = $this->resolveProvisionPeriod($from, $to, $days);
            $rawRows = $this->provisionRawRows($fromDate, $toDate, $bankAccountId, $costCenterId);
        }

        return $this->buildProvisionMatrix($rawRows, $fromDate, $toDate);
    }

    public function provisionExport(?string $from = null, ?string $to = null, int $days = 30, ?string $bankAccountId = null, ?string $costCenterId = null): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $data = $this->provision($from, $to, $days, $bankAccountId, $costCenterId);
        $costCenterLabel = $this->resolveReportScopeLabel($bankAccountId, $costCenterId);

        $fromLabel = Carbon::parse($data['from'])->format('d/m/Y');
        $toLabel = Carbon::parse($data['to'])->format('d/m/Y');
        $columnKeys = array_column($data['columns'], 'key');
        $columnLabels = array_column($data['columns'], 'label');

        return $this->streamXlsx('relatorio-provisao.xlsx', 'Provisão', function (Worksheet $sheet) use ($data, $fromLabel, $toLabel, $costCenterLabel, $columnKeys, $columnLabels): void {
            $headerRow = $this->applyXlsxTitleBlock(
                $sheet,
                'Relatório de provisão',
                [
                    "Período: {$fromLabel} até {$toLabel}",
                    "Conta bancária: {$costCenterLabel}",
                ],
                sprintf(
                    'Total a receber: R$ %s | Total a pagar: R$ %s | Saldo líquido: R$ %s',
                    number_format((float) $data['total_in'], 2, ',', '.'),
                    number_format((float) $data['total_out'], 2, ',', '.'),
                    number_format((float) $data['grand_total']['total'], 2, ',', '.'),
                ),
            );

            $columnCount = count($columnLabels) + 2;
            $headers = array_merge(['Conta'], $columnLabels, ['Total']);
            $row = $headerRow + 1;

            foreach ($data['groups'] as $group) {
                $sheet->setCellValue("A{$row}", $group['bank_account']);
                $this->applyXlsxSectionBanner($sheet, $row, $columnCount);
                $row++;

                $groupHeaderRow = $row;
                $sheet->fromArray($headers, null, "A{$row}");
                $this->applyXlsxColumnHeader($sheet, $groupHeaderRow, $columnCount, 'FFF3F4F6');
                $row++;

                $dataStartRow = $row;

                foreach ($group['rows'] as $accountRow) {
                    $cells = [$accountRow['description']];

                    foreach ($columnKeys as $key) {
                        $cells[] = $this->xlsxMoney($accountRow['amounts'][$key] ?? null);
                    }

                    $cells[] = null;
                    $sheet->fromArray($cells, null, "A{$row}");
                    $row++;
                }

                $subtotalCells = ['Subtotal'];

                foreach ($columnKeys as $key) {
                    $subtotalCells[] = $this->xlsxMoney($group['subtotal']['amounts'][$key] ?? null);
                }

                $subtotalCells[] = $this->xlsxMoney($group['subtotal']['total']);
                $sheet->fromArray($subtotalCells, null, "A{$row}");
                $this->applyXlsxSubtotalRow($sheet, $row, $columnCount);
                $this->applyXlsxDataArea($sheet, $dataStartRow, $row - 1, $columnCount, 1, false);
                $row += 2;
            }

            $sheet->setCellValue("A{$row}", 'TOTAL GERAL');
            $this->applyXlsxSectionBanner($sheet, $row, $columnCount);
            $row++;

            $grandHeaderRow = $row;
            $sheet->fromArray($headers, null, "A{$row}");
            $this->applyXlsxColumnHeader($sheet, $grandHeaderRow, $columnCount, 'FFF3F4F6');
            $row++;

            $grandCells = ['Total geral'];

            foreach ($columnKeys as $key) {
                $grandCells[] = $this->xlsxMoney($data['grand_total']['amounts'][$key] ?? null);
            }

            $grandCells[] = $this->xlsxMoney($data['grand_total']['total']);
            $grandRow = $row;
            $sheet->fromArray($grandCells, null, "A{$row}");
            $this->applyXlsxTotalRow($sheet, $grandRow, $columnCount, true);

            $this->applyXlsxColumnWidths($sheet, $columnCount, 36, 14);
        });
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveProvisionPeriod(?string $from, ?string $to, int $days): array
    {
        if ($from !== null || $to !== null) {
            $fromDate = $from ? Carbon::parse($from)->startOfDay() : now()->startOfDay();
            $toDate = $to ? Carbon::parse($to)->endOfDay() : now()->addDays(min(max($days, 1), 365))->endOfDay();
        } else {
            $days = min(max($days, 1), 365);
            $fromDate = now()->startOfDay();
            $toDate = now()->addDays($days)->endOfDay();
        }

        if ($fromDate->gt($toDate)) {
            [$fromDate, $toDate] = [$toDate->copy()->startOfDay(), $fromDate->copy()->endOfDay()];
        }

        $periodDays = (int) $fromDate->copy()->startOfDay()->diffInDays($toDate->copy()->startOfDay());

        if ($periodDays > 365) {
            $toDate = $fromDate->copy()->addDays(365)->endOfDay();
        }

        return [$fromDate, $toDate];
    }

    /**
     * @param  list<array<string, mixed>>  $rawRows
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveProvisionAllTimePeriod(array $rawRows, int $days): array
    {
        $dueDates = array_filter(array_column($rawRows, 'due_date'));

        if ($dueDates === []) {
            return $this->resolveProvisionPeriod(null, null, $days);
        }

        $fromDate = Carbon::parse(min($dueDates))->startOfDay();
        $toDate = Carbon::parse(max($dueDates))->endOfDay();

        $periodDays = (int) $fromDate->copy()->startOfDay()->diffInDays($toDate->copy()->startOfDay());

        if ($periodDays > 365) {
            $toDate = $fromDate->copy()->addDays(365)->endOfDay();
        }

        return [$fromDate, $toDate];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function provisionRawRows(?Carbon $fromDate, ?Carbon $toDate, ?string $bankAccountId, ?string $costCenterId = null): array
    {
        $base = fn () => FinancialAccount::query()
            ->with(ClassificationSlices::withAccount())
            ->with(['bankAccount:id,uuid,name'])
            ->withSum('settlements', 'value')
            ->whereIn('status', [AccountStatus::Open->value, AccountStatus::Partial->value])
            ->countingFinancially()
            ->forBankAccount($bankAccountId)
            ->forCostCenter($costCenterId)
            ->when($fromDate !== null && $toDate !== null, fn ($q) => $q
                ->whereDate('due_date', '>=', $fromDate->toDateString())
                ->whereDate('due_date', '<=', $toDate->toDateString()));

        $futureAccounts = $base()->whereNull('recurrence_id')->whereNull('transfer_id')->whereNull('installment_group_id')->get();
        $installments = $base()->whereNotNull('installment_group_id')->get();
        $recurrences = $base()->whereNotNull('recurrence_id')->get();

        $rows = [];

        foreach ($futureAccounts->concat($installments)->concat($recurrences) as $account) {
            $remaining = round((float) $account->value - (float) ($account->settlements_sum_value ?? 0), 2);

            if ($remaining <= 0) {
                continue;
            }

            $signedBase = $account->type === AccountType::Receivable ? 1 : -1;

            foreach (ClassificationSlices::forAmount($account, $remaining) as $slice) {
                if (! $this->sliceMatchesCostCenter($slice, $costCenterId)) {
                    continue;
                }

                $rows[] = [
                    'bank_account_id' => $account->bank_account_id,
                    'bank_account_name' => $this->defaultCostCenterLabel($slice['cost_center_name']),
                    'account_id' => $account->uuid,
                    'account_description' => $account->description,
                    'due_date' => $account->due_date->toDateString(),
                    'amount' => round($signedBase * $slice['value'], 2),
                ];
            }
        }

        usort($rows, function (array $a, array $b): int {
            $dateCompare = strcmp($a['due_date'], $b['due_date']);

            if ($dateCompare !== 0) {
                return $dateCompare;
            }

            return strcmp($a['account_description'], $b['account_description']);
        });

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rawRows
     * @return array<string, mixed>
     */
    private function buildProvisionMatrix(array $rawRows, Carbon $fromDate, Carbon $toDate): array
    {
        $periodDays = (int) $fromDate->copy()->startOfDay()->diffInDays($toDate->copy()->startOfDay());
        $columns = [];
        $dayKeys = [];

        for ($i = 0; $i <= $periodDays; $i++) {
            $date = $fromDate->copy()->addDays($i);
            $key = $date->toDateString();
            $dayKeys[] = $key;
            $columns[] = [
                'key' => $key,
                'label' => $date->format('d/m'),
            ];
        }

        $groupsMap = [];

        foreach ($rawRows as $row) {
            $costCenter = $row['bank_account_name'];

            if (! isset($groupsMap[$costCenter])) {
                $groupsMap[$costCenter] = [
                    'bank_account_id' => $row['bank_account_id'],
                    'bank_account' => $costCenter,
                    'rows' => [],
                    'subtotal' => [
                        'amounts' => array_fill_keys($dayKeys, 0.0),
                        'total' => 0.0,
                    ],
                ];
            }

            $amounts = array_fill_keys($dayKeys, null);
            $dueDate = $row['due_date'];

            if (array_key_exists($dueDate, $amounts)) {
                $amounts[$dueDate] = $row['amount'];
                $groupsMap[$costCenter]['subtotal']['amounts'][$dueDate] += $row['amount'];
                $groupsMap[$costCenter]['subtotal']['total'] += $row['amount'];
            }

            $groupsMap[$costCenter]['rows'][] = [
                'account_id' => $row['account_id'],
                'description' => $row['account_description'],
                'due_date' => $dueDate,
                'amounts' => $amounts,
                'total' => $row['amount'],
            ];
        }

        $groups = array_values($groupsMap);
        usort($groups, fn (array $a, array $b): int => strcmp($a['bank_account'], $b['bank_account']));

        foreach ($groups as &$group) {
            usort($group['rows'], function (array $a, array $b): int {
                $dateCompare = strcmp($a['due_date'], $b['due_date']);

                if ($dateCompare !== 0) {
                    return $dateCompare;
                }

                return strcmp($a['description'], $b['description']);
            });

            foreach ($group['subtotal']['amounts'] as $key => $value) {
                $group['subtotal']['amounts'][$key] = $value == 0.0 ? null : round($value, 2);
            }

            $group['subtotal']['total'] = round($group['subtotal']['total'], 2);
        }

        unset($group);

        $grandAmounts = array_fill_keys($dayKeys, 0.0);
        $grandTotal = 0.0;

        foreach ($rawRows as $row) {
            if (array_key_exists($row['due_date'], $grandAmounts)) {
                $grandAmounts[$row['due_date']] += $row['amount'];
                $grandTotal += $row['amount'];
            }
        }

        foreach ($grandAmounts as $key => $value) {
            $grandAmounts[$key] = $value == 0.0 ? null : round($value, 2);
        }

        $totalIn = round(array_sum(array_map(
            fn (array $row): float => $row['amount'] > 0 ? $row['amount'] : 0.0,
            $rawRows,
        )), 2);

        $totalOut = round(abs(array_sum(array_map(
            fn (array $row): float => $row['amount'] < 0 ? $row['amount'] : 0.0,
            $rawRows,
        ))), 2);

        return [
            'from' => $fromDate->toDateString(),
            'to' => $toDate->toDateString(),
            'columns' => $columns,
            'rows' => $rawRows,
            'groups' => $groups,
            'grand_total' => [
                'amounts' => $grandAmounts,
                'total' => round($grandTotal, 2),
            ],
            'total_in' => $totalIn,
            'total_out' => $totalOut,
        ];
    }

    /**
     * Relatório por categoria (RF026).
     *
     * @return array<string, mixed>
     */
    public function byCategory(?string $from = null, ?string $to = null, ?string $bankAccountId = null, ?string $costCenterId = null, ?string $categoryId = null): array
    {
        $allTime = $from === null && $to === null;

        $settlementsQuery = Settlement::query()
            ->countingFinancially()
            ->forBankAccount($bankAccountId)
            ->forCostCenter($costCenterId)
            ->forCategory($categoryId)
            ->with(['account' => fn ($q) => $q->with(ClassificationSlices::withAccount())]);

        if (! $allTime) {
            $fromDate = Carbon::parse($from)->startOfDay();
            $toDate = Carbon::parse($to)->endOfDay();

            $settlementsQuery
                ->whereDate('settled_at', '>=', $fromDate->toDateString())
                ->whereDate('settled_at', '<=', $toDate->toDateString());
        }

        $settlements = $settlementsQuery->get();

        if ($allTime) {
            $settledDates = $settlements->pluck('settled_at')->filter();

            if ($settledDates->isEmpty()) {
                $fromDate = now()->startOfMonth();
                $toDate = now()->endOfMonth();
            } else {
                $fromDate = Carbon::parse($settledDates->min())->startOfMonth();
                $toDate = Carbon::parse($settledDates->max())->endOfMonth();
            }
        }

        $expense = [];
        $groupsMap = [];

        foreach ($settlements as $settlement) {
            $account = $settlement->account;

            if ($account === null) {
                continue;
            }

            foreach (ClassificationSlices::forAmount($account, (float) $settlement->value) as $slice) {
                if (! $this->sliceMatchesCostCenter($slice, $costCenterId)) {
                    continue;
                }

                if (! ClassificationSlices::matchesCategory($slice, $categoryId)) {
                    continue;
                }

                if ($slice['category_type'] !== CategoryType::Expense->value || $slice['category_name'] === null) {
                    continue;
                }

                $costCenter = $this->defaultCostCenterLabel($slice['cost_center_name']);
                $key = $slice['category_name'];

                if (! isset($expense[$key])) {
                    $expense[$key] = 0.0;
                }

                $expense[$key] = round($expense[$key] + $slice['value'], 2);

                if (! isset($groupsMap[$costCenter])) {
                    $groupsMap[$costCenter] = [
                        'bank_account' => $costCenter,
                        'expense' => [],
                        'total_expense' => 0.0,
                    ];
                }

                if (! isset($groupsMap[$costCenter]['expense'][$key])) {
                    $groupsMap[$costCenter]['expense'][$key] = 0.0;
                }

                $groupsMap[$costCenter]['expense'][$key] = round($groupsMap[$costCenter]['expense'][$key] + $slice['value'], 2);
            }
        }

        $groups = $this->finalizeCategoryGroups($groupsMap);

        return [
            'from' => $allTime ? null : $fromDate->toDateString(),
            'to' => $allTime ? null : $toDate->toDateString(),
            'expense' => $this->asList($expense),
            'groups' => $groups,
            'matrix' => $this->buildCategoryMatrix($settlements, $fromDate, $toDate, $costCenterId, $categoryId),
        ];
    }

    /**
     * Matriz pivot do relatório por categoria: centro de custo → categoria → subcategoria × mês.
     *
     * @param  \Illuminate\Support\Collection<int, Settlement>  $settlements
     * @return array<string, mixed>
     */
    private function buildCategoryMatrix($settlements, Carbon $from, Carbon $to, ?string $costCenterId = null, ?string $categoryId = null): array
    {
        [$columns, $monthKeys] = $this->buildMonthColumns($from, $to);
        $groupsMap = [];

        foreach ($settlements as $settlement) {
            $account = $settlement->account;

            if ($account === null) {
                continue;
            }

            $monthKey = Carbon::parse($settlement->settled_at)->format('Y-m');

            if (! in_array($monthKey, $monthKeys, true)) {
                continue;
            }

            foreach (ClassificationSlices::forAmount($account, (float) $settlement->value) as $slice) {
                if (! $this->sliceMatchesCostCenter($slice, $costCenterId)) {
                    continue;
                }

                if (! ClassificationSlices::matchesCategory($slice, $categoryId)) {
                    continue;
                }

                if ($slice['category_type'] !== CategoryType::Expense->value || $slice['category_name'] === null) {
                    continue;
                }

                $costCenter = $this->defaultCostCenterLabel($slice['cost_center_name']);
                $categoryName = $slice['category_name'];
                $amount = $slice['value'];
                $accountKey = $account->uuid.':'.($slice['allocation_id'] ?? 'header');

                if (! isset($groupsMap[$costCenter])) {
                    $groupsMap[$costCenter] = [
                        'bank_account' => $costCenter,
                        'categories' => [],
                        'subtotal' => [
                            'amounts' => array_fill_keys($monthKeys, 0.0),
                            'total' => 0.0,
                        ],
                    ];
                }

                if (! isset($groupsMap[$costCenter]['categories'][$categoryName])) {
                    $groupsMap[$costCenter]['categories'][$categoryName] = [
                        'category' => $categoryName,
                        'direct_rows' => [],
                        'subcategories' => [],
                        'subtotal' => [
                            'amounts' => array_fill_keys($monthKeys, 0.0),
                            'total' => 0.0,
                        ],
                    ];
                }

                if ($slice['subcategory_name'] === null) {
                    $rowBucket = &$groupsMap[$costCenter]['categories'][$categoryName]['direct_rows'];
                } else {
                    $subcategoryName = $slice['subcategory_name'];

                    if (! isset($groupsMap[$costCenter]['categories'][$categoryName]['subcategories'][$subcategoryName])) {
                        $groupsMap[$costCenter]['categories'][$categoryName]['subcategories'][$subcategoryName] = [
                            'subcategory' => $subcategoryName,
                            'rows' => [],
                            'subtotal' => [
                                'amounts' => array_fill_keys($monthKeys, 0.0),
                                'total' => 0.0,
                            ],
                        ];
                    }

                    $rowBucket = &$groupsMap[$costCenter]['categories'][$categoryName]['subcategories'][$subcategoryName]['rows'];
                }

                if (! isset($rowBucket[$accountKey])) {
                    $rowBucket[$accountKey] = [
                        'label' => $account->description,
                        'amounts' => array_fill_keys($monthKeys, 0.0),
                        'total' => 0.0,
                    ];
                }

                $rowBucket[$accountKey]['amounts'][$monthKey] += $amount;
                $rowBucket[$accountKey]['total'] += $amount;
                $groupsMap[$costCenter]['categories'][$categoryName]['subtotal']['amounts'][$monthKey] += $amount;
                $groupsMap[$costCenter]['categories'][$categoryName]['subtotal']['total'] += $amount;

                if ($slice['subcategory_name'] !== null) {
                    $subcategoryName = $slice['subcategory_name'];
                    $groupsMap[$costCenter]['categories'][$categoryName]['subcategories'][$subcategoryName]['subtotal']['amounts'][$monthKey] += $amount;
                    $groupsMap[$costCenter]['categories'][$categoryName]['subcategories'][$subcategoryName]['subtotal']['total'] += $amount;
                }

                $groupsMap[$costCenter]['subtotal']['amounts'][$monthKey] += $amount;
                $groupsMap[$costCenter]['subtotal']['total'] += $amount;
            }
        }

        $groups = [];

        foreach ($groupsMap as $group) {
            $categories = array_values($group['categories']);

            usort($categories, fn (array $a, array $b): int => $b['subtotal']['total'] <=> $a['subtotal']['total']);

            foreach ($categories as &$category) {
                $category['direct_rows'] = $this->finalizeCategoryMatrixRows($category['direct_rows']);

                $subcategories = array_values($category['subcategories']);
                usort($subcategories, fn (array $a, array $b): int => $b['subtotal']['total'] <=> $a['subtotal']['total']);

                foreach ($subcategories as &$subcategory) {
                    $subcategory['rows'] = $this->finalizeCategoryMatrixRows($subcategory['rows']);
                    $subcategory['subtotal']['amounts'] = $this->normalizeMatrixAmounts($subcategory['subtotal']['amounts']);
                    $subcategory['subtotal']['total'] = round($subcategory['subtotal']['total'], 2);
                }

                unset($subcategory);

                $category['subcategories'] = $subcategories;
                $category['subtotal']['amounts'] = $this->normalizeMatrixAmounts($category['subtotal']['amounts']);
                $category['subtotal']['total'] = round($category['subtotal']['total'], 2);
            }

            unset($category);

            $group['categories'] = $categories;
            $group['subtotal']['amounts'] = $this->normalizeMatrixAmounts($group['subtotal']['amounts']);
            $group['subtotal']['total'] = round($group['subtotal']['total'], 2);
            $groups[] = $group;
        }

        usort($groups, fn (array $a, array $b): int => strcmp($a['bank_account'], $b['bank_account']));

        $grandAmounts = array_fill_keys($monthKeys, 0.0);
        $grandTotal = 0.0;

        foreach ($groupsMap as $group) {
            foreach ($monthKeys as $key) {
                $grandAmounts[$key] += $group['subtotal']['amounts'][$key];
            }

            $grandTotal += $group['subtotal']['total'];
        }

        return [
            'columns' => $columns,
            'groups' => $groups,
            'grand_total' => [
                'amounts' => $this->normalizeMatrixAmounts($grandAmounts),
                'total' => round($grandTotal, 2),
            ],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $rowsMap
     * @return list<array<string, mixed>>
     */
    private function finalizeCategoryMatrixRows(array $rowsMap): array
    {
        $rows = array_values($rowsMap);

        usort($rows, fn (array $a, array $b): int => $b['total'] <=> $a['total'] ?: strcmp($a['label'], $b['label']));

        foreach ($rows as &$row) {
            $row['amounts'] = $this->normalizeMatrixAmounts($row['amounts']);
            $row['total'] = round($row['total'], 2);
        }

        unset($row);

        return $rows;
    }

    /**
     * @return array{0: list<array{key: string, label: string}>, 1: list<string>}
     */
    private function buildMonthColumns(Carbon $from, Carbon $to): array
    {
        $columns = [];
        $monthKeys = [];
        $current = $from->copy()->startOfMonth();
        $end = $to->copy()->startOfMonth();

        while ($current->lte($end)) {
            $key = $current->format('Y-m');
            $monthKeys[] = $key;
            $columns[] = [
                'key' => $key,
                'label' => $this->monthAbbreviation($current),
            ];
            $current->addMonth();
        }

        return [$columns, $monthKeys];
    }

    private function monthAbbreviation(Carbon $date): string
    {
        return match ((int) $date->month) {
            1 => 'JAN',
            2 => 'FEV',
            3 => 'MAR',
            4 => 'ABR',
            5 => 'MAI',
            6 => 'JUN',
            7 => 'JUL',
            8 => 'AGO',
            9 => 'SET',
            10 => 'OUT',
            11 => 'NOV',
            12 => 'DEZ',
        };
    }

    /**
     * @param  array<string, float>  $amounts
     * @return array<string, float|null>
     */
    private function normalizeMatrixAmounts(array $amounts): array
    {
        foreach ($amounts as $key => $value) {
            $amounts[$key] = $value == 0.0 ? null : round($value, 2);
        }

        return $amounts;
    }

    /**
     * Resumo mensal por centro de custo (despesas liquidadas, colunas por mês).
     *
     * @return array<string, mixed>
     */
    public function monthlySummary(?string $from = null, ?string $to = null, ?string $bankAccountId = null, ?string $costCenterId = null): array
    {
        $allTime = ($from === null || $from === '') && ($to === null || $to === '');
        $from = $allTime ? null : ($from ? Carbon::parse($from)->startOfDay() : now()->startOfMonth());
        $to = $allTime ? null : ($to ? Carbon::parse($to)->endOfDay() : now()->endOfMonth());

        $settlements = Settlement::query()
            ->countingFinancially()
            ->forBankAccount($bankAccountId)
            ->forCostCenter($costCenterId)
            ->with(['account' => fn ($q) => $q->with(ClassificationSlices::withAccount())])
            ->when(! $allTime, fn ($q) => $q
                ->whereDate('settled_at', '>=', $from->toDateString())
                ->whereDate('settled_at', '<=', $to->toDateString()))
            ->get();

        if ($allTime) {
            [$rangeFrom, $rangeTo] = $this->resolveSettledRange($settlements, fn () => now()->startOfMonth(), fn () => now()->endOfMonth());
            $from = $rangeFrom->startOfMonth();
            $to = $rangeTo->endOfMonth();
        }

        [$columns, $monthKeys] = $this->buildMonthColumns($from, $to);

        $rowsMap = [];

        $costCenters = CostCenter::query()->orderBy('name');

        if ($costCenterId !== null && $costCenterId !== '') {
            $costCenters->where('uuid', $costCenterId);
        }

        foreach ($costCenters->get() as $costCenter) {
            $rowsMap[$costCenter->uuid] = [
                'bank_account_id' => $costCenter->uuid,
                'bank_account' => $costCenter->name,
                'amounts' => array_fill_keys($monthKeys, 0.0),
                'total' => 0.0,
            ];
        }

        foreach ($settlements as $settlement) {
            $account = $settlement->account;

            if ($account === null) {
                continue;
            }

            $monthKey = Carbon::parse($settlement->settled_at)->format('Y-m');

            if (! in_array($monthKey, $monthKeys, true)) {
                continue;
            }

            foreach (ClassificationSlices::forAmount($account, (float) $settlement->value) as $slice) {
                if (! $this->sliceMatchesCostCenter($slice, $costCenterId)) {
                    continue;
                }

                if ($slice['category_type'] !== CategoryType::Expense->value) {
                    continue;
                }

                $rowKey = $slice['cost_center_id'] ?? '__none__';

                if (! isset($rowsMap[$rowKey])) {
                    $rowsMap[$rowKey] = [
                        'bank_account_id' => $slice['cost_center_id'],
                        'bank_account' => $this->defaultCostCenterLabel($slice['cost_center_name']),
                        'amounts' => array_fill_keys($monthKeys, 0.0),
                        'total' => 0.0,
                    ];
                }

                $amount = round((float) $slice['value'], 2);
                $rowsMap[$rowKey]['amounts'][$monthKey] += $amount;
                $rowsMap[$rowKey]['total'] += $amount;
            }
        }

        $rows = array_values(array_filter($rowsMap, fn (array $row): bool => $row['total'] != 0.0));
        usort($rows, fn (array $a, array $b): int => $b['total'] <=> $a['total'] ?: strcmp($a['bank_account'], $b['bank_account']));

        $grandAmounts = array_fill_keys($monthKeys, 0.0);
        $grandTotal = 0.0;

        foreach ($rows as &$row) {
            foreach ($monthKeys as $key) {
                $grandAmounts[$key] += $row['amounts'][$key];
            }

            $row['amounts'] = $this->normalizeMatrixAmounts($row['amounts']);
            $row['total'] = round($row['total'], 2);
            $grandTotal += $row['total'];
        }

        unset($row);

        $monthCount = max(count($monthKeys), 1);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'columns' => $columns,
            'rows' => $rows,
            'grand_total' => [
                'amounts' => $this->normalizeMatrixAmounts($grandAmounts),
                'total' => round($grandTotal, 2),
            ],
            'monthly_average' => round($grandTotal / $monthCount, 2),
        ];
    }

    /**
     * Relatório por conta bancária (RF027): saldo inicial, entradas, saídas e saldo.
     *
     * @return array<string, mixed>
     */
    public function byCostCenter(?string $bankAccountId = null): array
    {
        $costCenters = BankAccount::query()
            ->when($bankAccountId, fn ($q) => $q->where('uuid', $bankAccountId))
            ->orderBy('name')
            ->get();

        $rows = [];

        foreach ($costCenters as $costCenter) {
            $income = (float) Settlement::query()
                ->countingFinancially()
                ->whereHas('account', function ($q) use ($costCenter): void {
                    $q->where('type', AccountType::Receivable->value)
                        ->where(function ($inner) use ($costCenter): void {
                            $inner->where('bank_account_id', $costCenter->uuid)
                                ->orWhere(function ($card) use ($costCenter): void {
                                    $card->where('is_card_purchase', true)
                                        ->whereHas('creditCard', fn ($c) => $c->where('bank_account_id', $costCenter->uuid));
                                });
                        });
                })
                ->sum('value');

            $expense = (float) Settlement::query()
                ->countingFinancially()
                ->whereHas('account', function ($q) use ($costCenter): void {
                    $q->where('type', AccountType::Payable->value)
                        ->where(function ($inner) use ($costCenter): void {
                            $inner->where('bank_account_id', $costCenter->uuid)
                                ->orWhere(function ($card) use ($costCenter): void {
                                    $card->where('is_card_purchase', true)
                                        ->whereHas('creditCard', fn ($c) => $c->where('bank_account_id', $costCenter->uuid));
                                });
                        });
                })
                ->sum('value');

            $rows[] = [
                'bank_account_id' => $costCenter->uuid,
                'bank_account' => $costCenter->name,
                'initial_balance' => (float) $costCenter->initial_balance,
                'income' => round($income, 2),
                'expense' => round($expense, 2),
                'balance' => round((float) $costCenter->initial_balance + $income - $expense, 2),
            ];
        }

        return ['rows' => $rows];
    }

    /**
     * Demonstrativo de fluxo de caixa (RF028): realizado, projetado e comparativo.
     *
     * @return array<string, mixed>
     */
    public function cashFlow(?string $from = null, ?string $to = null, int $days = 30, ?string $bankAccountId = null, ?string $costCenterId = null): array
    {
        $realized = $this->cashFlow->realized($from, $to, $bankAccountId, null, $costCenterId);
        $projected = $this->cashFlow->projected(null, null, $days, $bankAccountId, null, $costCenterId);

        $groups = [];

        if ($bankAccountId || $costCenterId) {
            $groups[] = [
                'bank_account' => $this->resolveReportScopeLabel($bankAccountId, $costCenterId),
                'realized_net' => round($realized['total_in'] - $realized['total_out'], 2),
                'projected_net' => round($projected['total_in'] - $projected['total_out'], 2),
                'expected_final_balance' => round($realized['final_balance'] + $projected['total_in'] - $projected['total_out'], 2),
                'total_in' => round($realized['total_in'] + $projected['total_in'], 2),
                'total_out' => round($realized['total_out'] + $projected['total_out'], 2),
            ];
        } else {
            $groups = $this->cashFlowGroups($from, $to, $days);
        }

        return [
            'realized' => [
                'from' => $realized['from'],
                'to' => $realized['to'],
                'opening_balance' => $realized['opening_balance'],
                'total_in' => $realized['total_in'],
                'total_out' => $realized['total_out'],
                'final_balance' => $realized['final_balance'],
            ],
            'projected' => [
                'days' => $projected['days'],
                'opening_balance' => $projected['opening_balance'],
                'total_in' => $projected['total_in'],
                'total_out' => $projected['total_out'],
            ],
            'comparative' => [
                'realized_net' => round($realized['total_in'] - $realized['total_out'], 2),
                'projected_net' => round($projected['total_in'] - $projected['total_out'], 2),
                'expected_final_balance' => round($realized['final_balance'] + $projected['total_in'] - $projected['total_out'], 2),
            ],
            'groups' => $groups,
        ];
    }

    /**
     * Relatório de contas a pagar por centro de custo (RF029): contas em aberto
     * (vencidas, do dia e futuras) para planejamento de pagamentos.
     *
     * @return array<string, mixed>
     */
    public function payables(?string $from = null, ?string $to = null, ?string $bankAccountId = null, ?string $costCenterId = null): array
    {
        $allTime = ($from === null || $from === '') && ($to === null || $to === '');
        $from = $allTime ? null : ($from ? Carbon::parse($from)->startOfDay() : now()->startOfMonth());
        $to = $allTime ? null : ($to ? Carbon::parse($to)->endOfDay() : now()->endOfDay());
        $today = now()->startOfDay();
        $todayString = $today->toDateString();

        $accounts = FinancialAccount::query()
            ->with(array_merge(ClassificationSlices::withAccount(), ['bankAccount:id,uuid,name']))
            ->withSum('settlements', 'value')
            ->where('type', AccountType::Payable)
            ->whereIn('status', [AccountStatus::Open->value, AccountStatus::Partial->value])
            ->countingFinancially()
            ->forBankAccount($bankAccountId)
            ->forCostCenter($costCenterId)
            ->when(! $allTime, fn ($q) => $q
                ->whereDate('due_date', '<=', $to->toDateString())
                ->where(function ($inner) use ($from, $today): void {
                    $inner->whereDate('due_date', '>=', $from->toDateString())
                        ->orWhereDate('due_date', '<', $today->toDateString());
                }))
            ->orderBy('due_date')
            ->orderBy('description')
            ->get();

        if ($allTime) {
            $dueDates = $accounts->pluck('due_date')->filter();

            if ($dueDates->isNotEmpty()) {
                $from = Carbon::parse($dueDates->min())->startOfDay();
                $to = Carbon::parse($dueDates->max())->endOfDay();
            } else {
                $from = now()->startOfMonth();
                $to = now()->endOfDay();
            }
        }

        $rows = [];
        $totalOpen = 0.0;
        $totalOverdue = 0.0;

        foreach ($accounts as $account) {
            $remaining = round((float) $account->value - (float) ($account->settlements_sum_value ?? 0), 2);

            if ($remaining <= 0) {
                continue;
            }

            $isOverdue = $account->due_date->lt($today);
            $isDueToday = $account->due_date->toDateString() === $todayString;

            foreach (ClassificationSlices::forAmount($account, $remaining) as $slice) {
                if (! $this->sliceMatchesCostCenter($slice, $costCenterId)) {
                    continue;
                }

                $rows[] = [
                    'id' => $slice['allocation_id']
                        ? $account->uuid.':'.$slice['allocation_id']
                        : $account->uuid,
                    'description' => $account->description,
                    'counterparty' => $account->counterparty,
                    'bank_account_id' => $account->bank_account_id,
                    'bank_account' => $slice['cost_center_name'],
                    'category' => $slice['category_name'],
                    'value' => $slice['value'],
                    'remaining_amount' => $slice['value'],
                    'due_date' => $account->due_date->toDateString(),
                    'installment' => $account->installment_total > 1 ? "{$account->installment_number}/{$account->installment_total}" : null,
                    'status' => $account->status->value,
                    'is_overdue' => $isOverdue,
                    'is_due_today' => $isDueToday,
                ];

                $totalOpen += $slice['value'];

                if ($isOverdue || $isDueToday) {
                    $totalOverdue += $slice['value'];
                }
            }
        }

        return [
            'reference_date' => $todayString,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'bank_account_id' => $bankAccountId,
            'bank_account' => $bankAccountId ? BankAccount::query()->where('uuid', $bankAccountId)->value('name') : null,
            'accounts' => $rows,
            'groups' => $this->payablesListingGroups($rows),
            'total_open' => round($totalOpen, 2),
            'total_overdue' => round($totalOverdue, 2),
            'count' => count($rows),
        ];
    }

    /**
     * @param  list<string>  $selectedIds
     * @return array<string, mixed>
     */
    public function payablesExport(?string $from = null, ?string $to = null, ?string $bankAccountId = null, array $selectedIds = [], ?string $costCenterId = null): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $data = $this->payables($from, $to, $bankAccountId, $costCenterId);
        $exportGroups = $this->buildPayablesExportGroups($data['accounts'], $selectedIds, $data['reference_date']);
        $summary = $this->buildPayablesSummary($exportGroups, $data['reference_date']);
        $fromLabel = Carbon::parse($data['from'])->format('d/m/Y');
        $toLabel = Carbon::parse($data['to'])->format('d/m/Y');
        $referenceLabel = Carbon::parse($data['reference_date'])->format('d/m/Y');
        $costCenterLabel = $this->resolveReportScopeLabel($bankAccountId, $costCenterId);

        return $this->streamXlsx('contas-a-pagar.xlsx', 'Contas a pagar', function (Worksheet $sheet) use ($exportGroups, $summary, $fromLabel, $toLabel, $referenceLabel, $costCenterLabel): void {
            $row = $this->applyXlsxTitleBlock(
                $sheet,
                'Relatório de contas a pagar',
                [
                    "Período: {$fromLabel} até {$toLabel}",
                    "Conta bancária: {$costCenterLabel}",
                    "Referência: {$referenceLabel}",
                ],
            );
            $columnCount = 3;

            foreach ($exportGroups as $group) {
                $sheet->setCellValue("A{$row}", $group['bank_account']);
                $this->applyXlsxSectionBanner($sheet, $row, $columnCount);
                $row++;

                if (count($group['overdue']['accounts']) > 0) {
                    $sheet->setCellValue("A{$row}", 'EM ATRASO');
                    $sheet->mergeCells("A{$row}:{$this->xlsxColumnLetter($columnCount)}{$row}");
                    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->getColor()->setARGB('FFFF0000');
                    $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $row++;

                    $headerRow = $row;
                    $sheet->fromArray(['Data', 'Descrição', 'Valor'], null, "A{$row}");
                    $row++;
                    $dataStartRow = $row;

                    foreach ($group['overdue']['accounts'] as $account) {
                        $sheet->fromArray([
                            Carbon::parse($account['due_date'])->format('d/m/Y'),
                            $account['description'],
                            $this->xlsxMoney($account['remaining_amount']),
                        ], null, "A{$row}");
                        $row++;
                    }

                    $this->applyXlsxColumnHeader($sheet, $headerRow, $columnCount, 'FFF3F4F6');
                    $this->applyXlsxDataArea($sheet, $dataStartRow, $row - 1, $columnCount, 2, false);

                    $sheet->setCellValue("A{$row}", 'TOTAL EM ATRASO');
                    $sheet->setCellValue('C'.$row, $this->xlsxMoney($group['overdue']['total']));
                    $this->applyXlsxFooterRow($sheet, $row, $columnCount);
                    $sheet->getStyle("A{$row}:{$this->xlsxColumnLetter($columnCount)}{$row}")->getFont()->getColor()->setARGB('FFFF0000');
                    $row += 2;
                }

                if (count($group['due_today']['accounts']) > 0) {
                    $sheet->setCellValue("A{$row}", "PAGOS EM {$referenceLabel}");
                    $sheet->mergeCells("A{$row}:{$this->xlsxColumnLetter($columnCount)}{$row}");
                    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->getColor()->setARGB('FF008000');
                    $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $row++;

                    $headerRow = $row;
                    $sheet->fromArray(['Data', 'Descrição', 'Valor'], null, "A{$row}");
                    $row++;
                    $dataStartRow = $row;

                    foreach ($group['due_today']['accounts'] as $account) {
                        $sheet->fromArray([
                            Carbon::parse($account['due_date'])->format('d/m/Y'),
                            $account['description'],
                            $this->xlsxMoney($account['remaining_amount']),
                        ], null, "A{$row}");
                        $row++;
                    }

                    $this->applyXlsxColumnHeader($sheet, $headerRow, $columnCount, 'FFF3F4F6');
                    $this->applyXlsxDataArea($sheet, $dataStartRow, $row - 1, $columnCount, 2, false);

                    $sheet->setCellValue("A{$row}", 'TOTAL PAGO');
                    $sheet->setCellValue('C'.$row, $this->xlsxMoney($group['due_today']['total']));
                    $this->applyXlsxFooterRow($sheet, $row, $columnCount);
                    $sheet->getStyle("A{$row}:{$this->xlsxColumnLetter($columnCount)}{$row}")->getFont()->getColor()->setARGB('FF008000');
                    $row += 2;
                }

                $row++;
            }

            $sheet->setCellValue("A{$row}", "RESUMO GERAL EM {$referenceLabel}");
            $sheet->mergeCells("A{$row}:{$this->xlsxColumnLetter($columnCount)}{$row}");
            $sheet->getStyle("A{$row}")->getFont()->setBold(true);
            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $row += 2;

            foreach ([
                ['data' => $summary['paid_today'], 'totalLabel' => 'TOTAL PAGOS', 'color' => 'FF008000'],
                ['data' => $summary['overdue'], 'totalLabel' => 'TOTAL EM ATRASO', 'color' => 'FFFF0000'],
            ] as $summaryBlock) {
                $sheet->setCellValue("A{$row}", $summaryBlock['data']['title']);
                $sheet->getStyle("A{$row}")->getFont()->setBold(true)->getColor()->setARGB($summaryBlock['color']);
                $row++;

                $headerRow = $row;
                $sheet->fromArray(['Centro de custo', 'Valor'], null, "A{$row}");
                $row++;
                $dataStartRow = $row;

                foreach ($summaryBlock['data']['rows'] as $summaryRow) {
                    $sheet->fromArray([
                        $summaryRow['bank_account'],
                        $this->xlsxMoney($summaryRow['amount']),
                    ], null, "A{$row}");
                    $row++;
                }

                $this->applyXlsxStandardTable(
                    $sheet,
                    headerRow: $headerRow,
                    dataStartRow: $dataStartRow,
                    dataEndRow: max($dataStartRow, $row - 1),
                    totalRow: null,
                    columnCount: 2,
                    labelColumns: 1,
                    labelBold: false,
                );

                $sheet->setCellValue("A{$row}", $summaryBlock['totalLabel']);
                $sheet->setCellValue('B'.$row, $this->xlsxMoney($summaryBlock['data']['total']));
                $this->applyXlsxFooterRow($sheet, $row, 2);
                $sheet->getStyle("A{$row}:B{$row}")->getFont()->getColor()->setARGB($summaryBlock['color']);
                $row += 2;
            }

            $this->applyXlsxColumnWidths($sheet, $columnCount, 36, 18);
        });
    }

    /**
     * @param  array<string, mixed>  $account
     */
    private function isPayablesReportOverdue(array $account, bool $selected): bool
    {
        return ! $selected && (($account['is_overdue'] ?? false) || ($account['is_due_today'] ?? false));
    }

    /**
     * @param  list<array<string, mixed>>  $accounts
     * @return list<array<string, mixed>>
     */
    private function payablesListingGroups(array $accounts): array
    {
        $groupsMap = [];

        foreach ($accounts as $account) {
            $costCenter = $this->defaultCostCenterLabel($account['bank_account'] ?? null);

            if (! isset($groupsMap[$costCenter])) {
                $groupsMap[$costCenter] = [
                    'bank_account' => $costCenter,
                    'bank_account_id' => $account['bank_account_id'] ?? null,
                    'accounts' => [],
                    'total_open' => 0.0,
                    'total_overdue' => 0.0,
                ];
            }

            $groupsMap[$costCenter]['accounts'][] = $account;
            $groupsMap[$costCenter]['total_open'] += (float) $account['remaining_amount'];

            if (($account['is_overdue'] ?? false) || ($account['is_due_today'] ?? false)) {
                $groupsMap[$costCenter]['total_overdue'] += (float) $account['remaining_amount'];
            }
        }

        $groups = [];

        foreach ($groupsMap as $group) {
            $group['total_open'] = round((float) $group['total_open'], 2);
            $group['total_overdue'] = round((float) $group['total_overdue'], 2);
            $groups[] = $group;
        }

        usort($groups, fn (array $a, array $b): int => strcmp($a['bank_account'], $b['bank_account']));

        return $groups;
    }

    /**
     * @param  list<array<string, mixed>>  $accounts
     * @param  list<string>  $selectedIds
     * @return list<array<string, mixed>>
     */
    private function buildPayablesExportGroups(array $accounts, array $selectedIds, string $referenceDate): array
    {
        $selectedSet = array_flip($selectedIds);
        $groupsMap = [];

        foreach ($accounts as $account) {
            $costCenter = $this->defaultCostCenterLabel($account['bank_account'] ?? null);

            if (! isset($groupsMap[$costCenter])) {
                $groupsMap[$costCenter] = [
                    'bank_account' => $costCenter,
                    'bank_account_id' => $account['bank_account_id'] ?? null,
                    'overdue' => [
                        'accounts' => [],
                        'total' => 0.0,
                    ],
                    'due_today' => [
                        'accounts' => [],
                        'total' => 0.0,
                    ],
                    'total_overdue' => 0.0,
                    'total_paid_today' => 0.0,
                ];
            }

            if ($this->isPayablesReportOverdue($account, isset($selectedSet[$account['id']]))) {
                $groupsMap[$costCenter]['overdue']['accounts'][] = $account;
                $groupsMap[$costCenter]['overdue']['total'] += (float) $account['remaining_amount'];
                $groupsMap[$costCenter]['total_overdue'] += (float) $account['remaining_amount'];
            }

            if (isset($selectedSet[$account['id']])) {
                $groupsMap[$costCenter]['due_today']['accounts'][] = $account;
                $groupsMap[$costCenter]['due_today']['total'] += (float) $account['remaining_amount'];
                $groupsMap[$costCenter]['total_paid_today'] += (float) $account['remaining_amount'];
            }
        }

        $groups = [];

        foreach ($groupsMap as $group) {
            if (count($group['overdue']['accounts']) === 0 && count($group['due_today']['accounts']) === 0) {
                continue;
            }

            usort($group['overdue']['accounts'], fn (array $a, array $b): int => strcmp($a['due_date'], $b['due_date']) ?: strcmp($a['description'], $b['description']));
            usort($group['due_today']['accounts'], fn (array $a, array $b): int => strcmp($a['due_date'], $b['due_date']) ?: strcmp($a['description'], $b['description']));

            $group['overdue']['total'] = round((float) $group['overdue']['total'], 2);
            $group['due_today']['total'] = round((float) $group['due_today']['total'], 2);
            $group['total_overdue'] = round((float) $group['total_overdue'], 2);
            $group['total_paid_today'] = round((float) $group['total_paid_today'], 2);
            $groups[] = $group;
        }

        usort($groups, fn (array $a, array $b): int => strcmp($a['bank_account'], $b['bank_account']));

        return $groups;
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @return array<string, mixed>
     */
    private function buildPayablesSummary(array $groups, string $referenceDate): array
    {
        $paidRows = [];
        $overdueRows = [];
        $totalPaid = 0.0;
        $totalOverdue = 0.0;

        foreach ($groups as $group) {
            $paidRows[] = [
                'bank_account' => $group['bank_account'],
                'amount' => $group['total_paid_today'],
            ];
            $overdueRows[] = [
                'bank_account' => $group['bank_account'],
                'amount' => $group['total_overdue'],
            ];
            $totalPaid += (float) $group['total_paid_today'];
            $totalOverdue += (float) $group['total_overdue'];
        }

        return [
            'reference_date' => $referenceDate,
            'paid_today' => [
                'title' => 'PAGOS',
                'rows' => $paidRows,
                'total' => round($totalPaid, 2),
            ],
            'overdue' => [
                'title' => 'EM ATRASO',
                'rows' => $overdueRows,
                'total' => round($totalOverdue, 2),
            ],
        ];
    }

    private function defaultCostCenterLabel(?string $name): string
    {
        return $name !== null && $name !== '' ? $name : 'Sem centro de custo';
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Settlement>  $settlements
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveSettledRange($settlements, callable $defaultFrom, callable $defaultTo): array
    {
        $settledDates = $settlements->pluck('settled_at')->filter();

        if ($settledDates->isEmpty()) {
            return [$defaultFrom(), $defaultTo()];
        }

        return [
            Carbon::parse($settledDates->min())->startOfDay(),
            Carbon::parse($settledDates->max())->endOfDay(),
        ];
    }

    /**
     * @param  array<string, mixed>  $slice
     */
    private function sliceMatchesCostCenter(array $slice, ?string $costCenterId): bool
    {
        if ($costCenterId === null || $costCenterId === '') {
            return true;
        }

        return ($slice['cost_center_id'] ?? null) === $costCenterId;
    }

    private function resolveCostCenterFilterLabel(?string $costCenterId): string
    {
        if ($costCenterId === null || $costCenterId === '') {
            return 'Todos os centros de custo';
        }

        return CostCenter::query()->where('uuid', $costCenterId)->value('name') ?? 'Centro de custo';
    }

    private function resolveCategoryFilterLabel(?string $categoryId): ?string
    {
        if ($categoryId === null || $categoryId === '') {
            return null;
        }

        return Category::query()->where('uuid', $categoryId)->value('name') ?? 'Categoria';
    }

    private function resolveReportScopeLabel(?string $bankAccountId, ?string $costCenterId): string
    {
        $parts = [];

        if ($bankAccountId !== null && $bankAccountId !== '') {
            $parts[] = $this->resolveCostCenterLabel($bankAccountId);
        }

        if ($costCenterId !== null && $costCenterId !== '') {
            $parts[] = $this->resolveCostCenterFilterLabel($costCenterId);
        }

        if ($parts === []) {
            return 'Todos os centros';
        }

        return implode(' · ', $parts);
    }

    /**
     * @param  array<string, array<string, mixed>>  $groupsMap
     * @return list<array<string, mixed>>
     */
    private function finalizeDailyGroups(array $groupsMap): array
    {
        $groups = [];

        foreach ($groupsMap as $group) {
            $group['total_paid'] = round((float) $group['total_paid'], 2);
            $group['total_received'] = round((float) $group['total_received'], 2);
            $group['balance'] = round($group['total_received'] - $group['total_paid'], 2);
            $groups[] = $group;
        }

        usort($groups, fn ($a, $b) => strcmp($a['bank_account'], $b['bank_account']));

        return $groups;
    }

    /**
     * @param  array<string, array<string, mixed>>  $groupsMap
     * @return list<array<string, mixed>>
     */
    private function finalizeWeeklyGroups(array $groupsMap): array
    {
        $groups = [];

        foreach ($groupsMap as $group) {
            $group['total_paid'] = round((float) $group['total_paid'], 2);
            $group['total_received'] = round((float) $group['total_received'], 2);
            $group['net_balance'] = round($group['total_received'] - $group['total_paid'], 2);
            $groups[] = $group;
        }

        usort($groups, fn ($a, $b) => $b['total_paid'] <=> $a['total_paid'] ?: strcmp($a['bank_account'], $b['bank_account']));

        return $groups;
    }

    /**
     * @param  array<string, array<string, mixed>>  $groupsMap
     * @return list<array<string, mixed>>
     */
    private function finalizeCategoryGroups(array $groupsMap): array
    {
        $groups = [];

        foreach ($groupsMap as $group) {
            $group['expense'] = $this->asList($group['expense']);
            $group['total_expense'] = round(array_sum(array_column($group['expense'], 'total')), 2);
            $groups[] = $group;
        }

        usort($groups, fn ($a, $b) => $b['total_expense'] <=> $a['total_expense'] ?: strcmp($a['bank_account'], $b['bank_account']));

        return $groups;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cashFlowGroups(?string $from, ?string $to, int $days): array
    {
        $groups = [];

        foreach (BankAccount::query()->orderBy('name')->get() as $costCenter) {
            $realized = $this->cashFlow->realized($from, $to, $costCenter->uuid, null);
            $projected = $this->cashFlow->projected(null, null, $days, $costCenter->uuid);

            $groups[] = [
                'bank_account' => $costCenter->name,
                'realized_net' => round($realized['total_in'] - $realized['total_out'], 2),
                'projected_net' => round($projected['total_in'] - $projected['total_out'], 2),
                'expected_final_balance' => round($realized['final_balance'] + $projected['total_in'] - $projected['total_out'], 2),
                'total_in' => round($realized['total_in'] + $projected['total_in'], 2),
                'total_out' => round($realized['total_out'] + $projected['total_out'], 2),
            ];
        }

        return $groups;
    }

    /**
     * @param  array<string, float>  $data
     * @return list<array{category: string, total: float}>
     */
    private function asList(array $data): array
    {
        $list = [];

        foreach ($data as $name => $total) {
            $list[] = ['category' => $name, 'total' => $total];
        }

        usort($list, fn ($a, $b) => $b['total'] <=> $a['total']);

        return $list;
    }

    private function resolveCostCenterLabel(?string $bankAccountId): string
    {
        if ($bankAccountId === null || $bankAccountId === '') {
            return 'Todas as contas';
        }

        return BankAccount::query()->where('uuid', $bankAccountId)->value('name') ?? 'Conta bancária';
    }

    /**
     * @param  callable(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet): void  $configure
     */
    private function streamXlsx(string $filename, string $sheetTitle, callable $configure): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($sheetTitle);
        $configure($sheet);

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);

        return response()->streamDownload(function () use ($writer): void {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function dailyExport(?string $date = null, ?string $bankAccountId = null, ?string $costCenterId = null): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $data = $this->daily($date, $bankAccountId, $costCenterId);
        $dateLabel = $data['date'] ? Carbon::parse($data['date'])->format('d/m/Y') : 'Todo o período';
        $costCenterLabel = $this->resolveReportScopeLabel($bankAccountId, $costCenterId);

        return $this->streamXlsx('relatorio-diario.xlsx', 'Diário', function (Worksheet $sheet) use ($data, $dateLabel, $costCenterLabel): void {
            $row = $this->applyXlsxTitleBlock(
                $sheet,
                'Relatório diário',
                [
                    "Data: {$dateLabel}",
                    "Conta bancária: {$costCenterLabel}",
                ],
            );
            $columnCount = 3;

            foreach ($data['groups'] as $group) {
                $sheet->setCellValue("A{$row}", $group['bank_account']);
                $this->applyXlsxSectionBanner($sheet, $row, $columnCount);
                $row++;

                foreach (['Pagamentos realizados' => $group['payments'], 'Recebimentos realizados' => $group['receipts']] as $title => $items) {
                    if (count($items) === 0) {
                        continue;
                    }

                    $sheet->setCellValue("A{$row}", $title);
                    $sheet->getStyle("A{$row}")->getFont()->setBold(true);
                    $row++;

                    $headerRow = $row;
                    $sheet->fromArray(['Descrição', 'Categoria', 'Valor'], null, "A{$row}");
                    $row++;

                    $dataStartRow = $row;

                    foreach ($items as $item) {
                        $sheet->fromArray([
                            $item['description'],
                            $item['category'] ?? '',
                            $this->xlsxMoney($item['value']),
                        ], null, "A{$row}");
                        $row++;
                    }

                    $this->applyXlsxColumnHeader($sheet, $headerRow, $columnCount, 'FFF3F4F6');
                    $this->applyXlsxDataArea($sheet, $dataStartRow, $row - 1, $columnCount, 2, false);
                    $this->applyXlsxCurrencyColumns($sheet, 3, 3, $dataStartRow, $row - 1);
                    $row++;
                }

                foreach ([
                    ['Total pago', $group['total_paid']],
                    ['Total recebido', $group['total_received']],
                    ['Saldo do centro', $group['balance']],
                ] as [$label, $value]) {
                    $sheet->setCellValue("A{$row}", $label);
                    $sheet->setCellValue('C'.$row, $this->xlsxMoney($value));
                    $this->applyXlsxFooterRow($sheet, $row, $columnCount);
                    $row++;
                }

                $row++;
            }

            foreach ([
                ['Total geral pago', $data['total_paid']],
                ['Total geral recebido', $data['total_received']],
                ['Saldo geral do dia', $data['balance']],
            ] as [$label, $value]) {
                $sheet->setCellValue("A{$row}", $label);
                $sheet->setCellValue('C'.$row, $this->xlsxMoney($value));
                $this->applyXlsxTotalRow($sheet, $row, $columnCount, true);
                $row++;
            }

            $this->applyXlsxColumnWidths($sheet, $columnCount, 36, 22);
        });
    }

    public function weeklyExport(?string $from = null, ?string $to = null, ?string $bankAccountId = null, ?string $costCenterId = null): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $data = $this->weekly($from, $to, $bankAccountId, $costCenterId);
        $fromLabel = Carbon::parse($data['from'])->format('d/m/Y');
        $toLabel = Carbon::parse($data['to'])->format('d/m/Y');
        $costCenterLabel = $this->resolveReportScopeLabel($bankAccountId, $costCenterId);

        return $this->streamXlsx('relatorio-semanal.xlsx', 'Semanal', function (Worksheet $sheet) use ($data, $fromLabel, $toLabel, $costCenterLabel): void {
            $headerRow = $this->applyXlsxTitleBlock(
                $sheet,
                'Relatório semanal',
                [
                    "Período: {$fromLabel} até {$toLabel}",
                    "Conta bancária: {$costCenterLabel}",
                ],
            );
            $columnCount = 4;

            $sheet->fromArray(['Centro de custo', 'Total pago', 'Total recebido', 'Saldo líquido'], null, "A{$headerRow}");

            $row = $headerRow + 1;
            $dataStartRow = $row;

            foreach ($data['groups'] as $group) {
                $sheet->fromArray([
                    $group['bank_account'],
                    $this->xlsxMoney($group['total_paid']),
                    $this->xlsxMoney($group['total_received']),
                    $this->xlsxMoney($group['net_balance']),
                ], null, "A{$row}");
                $row++;
            }

            $dataEndRow = $row - 1;
            $totalRow = $row + 1;

            $sheet->fromArray([
                'Total geral',
                $this->xlsxMoney($data['total_paid']),
                $this->xlsxMoney($data['total_received']),
                $this->xlsxMoney($data['net_balance']),
            ], null, "A{$totalRow}");

            $this->applyXlsxStandardTable(
                $sheet,
                headerRow: $headerRow,
                dataStartRow: $dataStartRow,
                dataEndRow: max($dataStartRow, $dataEndRow),
                totalRow: $totalRow,
                columnCount: $columnCount,
                labelColumns: 1,
                labelBold: true,
                grandTotal: true,
            );
        });
    }

    public function byCategoryExport(?string $from = null, ?string $to = null, ?string $bankAccountId = null, ?string $costCenterId = null, ?string $categoryId = null): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $data = $this->byCategory($from, $to, $bankAccountId, $costCenterId, $categoryId);
        $matrix = $data['matrix'];
        $fromLabel = Carbon::parse($data['from'])->format('d/m/Y');
        $toLabel = Carbon::parse($data['to'])->format('d/m/Y');
        $costCenterLabel = $this->resolveReportScopeLabel($bankAccountId, $costCenterId);
        $categoryLabel = $this->resolveCategoryFilterLabel($categoryId);
        $columnKeys = array_column($matrix['columns'], 'key');
        $columnLabels = array_column($matrix['columns'], 'label');

        return $this->streamXlsx('relatorio-por-categoria.xlsx', 'Por categoria', function (Worksheet $sheet) use ($matrix, $fromLabel, $toLabel, $costCenterLabel, $categoryLabel, $columnKeys, $columnLabels): void {
            $headerRow = $this->applyXlsxTitleBlock(
                $sheet,
                'Relatório por categoria',
                array_values(array_filter([
                    "Período: {$fromLabel} até {$toLabel}",
                    "Conta bancária: {$costCenterLabel}",
                    filled($categoryLabel) ? "Categoria: {$categoryLabel}" : null,
                ])),
                sprintf(
                    'Total geral: R$ %s',
                    number_format((float) $matrix['grand_total']['total'], 2, ',', '.'),
                ),
            );

            $columnCount = count($columnLabels) + 2;
            $headers = array_merge(['Descrição'], $columnLabels, ['Total geral']);
            $sheet->fromArray($headers, null, "A{$headerRow}");
            $this->applyXlsxColumnHeader($sheet, $headerRow, $columnCount);

            $row = $headerRow + 1;
            $dataStartRow = $row;

            foreach ($matrix['groups'] as $group) {
                $sheet->setCellValue("A{$row}", $group['bank_account']);
                $this->applyXlsxSectionBanner($sheet, $row, $columnCount);
                $row++;

                foreach ($group['categories'] as $category) {
                    $sheet->setCellValue("A{$row}", "{$category['category']} - Totais");
                    $categoryTotalCells = [];

                    foreach ($columnKeys as $key) {
                        $categoryTotalCells[] = $this->xlsxMoney($category['subtotal']['amounts'][$key] ?? null);
                    }

                    $categoryTotalCells[] = $this->xlsxMoney($category['subtotal']['total']);
                    $sheet->fromArray($categoryTotalCells, null, "B{$row}");
                    $this->applyXlsxSubtotalRow($sheet, $row, $columnCount, 'FFBFDBFE');
                    $row++;

                    foreach ($category['subcategories'] as $subcategory) {
                        $sheet->setCellValue("A{$row}", '    '.$subcategory['subcategory'].' - Totais');
                        $subtotalCells = [];

                        foreach ($columnKeys as $key) {
                            $subtotalCells[] = $this->xlsxMoney($subcategory['subtotal']['amounts'][$key] ?? null);
                        }

                        $subtotalCells[] = $this->xlsxMoney($subcategory['subtotal']['total']);
                        $sheet->fromArray($subtotalCells, null, "B{$row}");
                        $this->applyXlsxSubtotalRow($sheet, $row, $columnCount, 'FFF1F5F9');
                        $row++;
                    }
                }

                $sheet->setCellValue("A{$row}", "{$group['bank_account']} - Totais");
                $groupTotalCells = [];

                foreach ($columnKeys as $key) {
                    $groupTotalCells[] = $this->xlsxMoney($group['subtotal']['amounts'][$key] ?? null);
                }

                $groupTotalCells[] = $this->xlsxMoney($group['subtotal']['total']);
                $sheet->fromArray($groupTotalCells, null, "B{$row}");
                $this->applyXlsxSubtotalRow($sheet, $row, $columnCount, 'FF93C5FD');
                $row += 2;
            }

            $grandRow = $row;
            $sheet->setCellValue('A'.$row, 'Total geral');
            $grandCells = [];

            foreach ($columnKeys as $key) {
                $grandCells[] = $this->xlsxMoney($matrix['grand_total']['amounts'][$key] ?? null);
            }

            $grandCells[] = $this->xlsxMoney($matrix['grand_total']['total']);
            $sheet->fromArray($grandCells, null, 'B'.$row);
            $this->applyXlsxTotalRow($sheet, $grandRow, $columnCount, true);

            $this->applyXlsxDataArea($sheet, $dataStartRow, $grandRow - 1, $columnCount, 1, false);
            $this->applyXlsxColumnWidths($sheet, $columnCount, 40, 14);

            $lastColumn = $this->xlsxColumnLetter($columnCount);

            if ($grandRow > $dataStartRow) {
                $sheet->getStyle("{$lastColumn}{$dataStartRow}:{$lastColumn}".($grandRow - 1))
                    ->getFont()
                    ->getColor()
                    ->setARGB('FFDC2626');
            }

            $sheet->getStyle("B{$grandRow}:{$lastColumn}{$grandRow}")
                ->getFont()
                ->getColor()
                ->setARGB('FFDC2626');
        });
    }

    public function monthlySummaryExport(?string $from = null, ?string $to = null, ?string $bankAccountId = null, ?string $costCenterId = null): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $data = $this->monthlySummary($from, $to, $bankAccountId, $costCenterId);
        $fromLabel = Carbon::parse($data['from'])->format('d/m/Y');
        $toLabel = Carbon::parse($data['to'])->format('d/m/Y');
        $costCenterLabel = $this->resolveReportScopeLabel($bankAccountId, $costCenterId);
        $columnKeys = array_column($data['columns'], 'key');
        $columnLabels = array_column($data['columns'], 'label');

        return $this->streamXlsx('relatorio-resumo-mensal.xlsx', 'Resumo mensal', function (Worksheet $sheet) use ($data, $fromLabel, $toLabel, $costCenterLabel, $columnKeys, $columnLabels): void {
            $headerRow = $this->applyXlsxTitleBlock(
                $sheet,
                'Resumo mensal por centro de custo',
                [
                    "Período: {$fromLabel} até {$toLabel}",
                    "Conta bancária: {$costCenterLabel}",
                ],
                sprintf(
                    'Total geral: R$ %s | Média mês: R$ %s',
                    number_format((float) $data['grand_total']['total'], 2, ',', '.'),
                    number_format((float) $data['monthly_average'], 2, ',', '.'),
                ),
            );
            $row = $headerRow;
            $headers = array_merge(['Centro de custo'], $columnLabels, ['Total']);
            $columnCount = count($headers);
            $lastColumn = $this->xlsxColumnLetter($columnCount);

            $sheet->fromArray($headers, null, "A{$row}");
            $row++;

            $dataStartRow = $row;

            foreach ($data['rows'] as $item) {
                $cells = [$item['bank_account']];

                foreach ($columnKeys as $key) {
                    $cells[] = $this->xlsxMoney($item['amounts'][$key] ?? null);
                }

                $cells[] = $this->xlsxMoney($item['total']);
                $sheet->fromArray($cells, null, "A{$row}");
                $row++;
            }

            $dataEndRow = $row - 1;
            $totalRow = $row;
            $totalCells = ['Total'];

            foreach ($columnKeys as $key) {
                $totalCells[] = $this->xlsxMoney($data['grand_total']['amounts'][$key] ?? null);
            }

            $totalCells[] = $this->xlsxMoney($data['grand_total']['total']);
            $sheet->fromArray($totalCells, null, "A{$row}");
            $row++;

            $averageRow = $row;
            $mergeUntilColumn = $this->xlsxColumnLetter(max(1, $columnCount - 1));
            $sheet->setCellValue("A{$averageRow}", 'Média mês');
            $sheet->mergeCells("A{$averageRow}:{$mergeUntilColumn}{$averageRow}");
            $sheet->setCellValue("{$lastColumn}{$averageRow}", $this->xlsxMoney($data['monthly_average']));

            $this->applyMonthlySummarySheetStyles(
                $sheet,
                headerRow: $headerRow,
                dataStartRow: $dataStartRow,
                dataEndRow: max($dataStartRow, $dataEndRow),
                totalRow: $totalRow,
                averageRow: $averageRow,
                columnCount: $columnCount,
            );
        });
    }

    private function xlsxColumnLetter(int $columnIndex): string
    {
        return Coordinate::stringFromColumnIndex($columnIndex);
    }

    private function xlsxMoney(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return round((float) $value, 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function xlsxThinBorder(): array
    {
        return [
            'borderStyle' => Border::BORDER_THIN,
            'color' => ['argb' => 'FFE5E7EB'],
        ];
    }

    private function xlsxCurrencyFormat(): string
    {
        return '"R$ "#,##0.00;-"R$ "#,##0.00';
    }

    /**
     * @param  list<string>  $subtitleLines
     */
    private function applyXlsxTitleBlock(Worksheet $sheet, string $title, array $subtitleLines = [], ?string $summaryLine = null): int
    {
        $sheet->setCellValue('A1', $title);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $row = 2;

        foreach ($subtitleLines as $line) {
            $sheet->setCellValue("A{$row}", $line);
            $row++;
        }

        if ($summaryLine !== null) {
            $sheet->setCellValue("A{$row}", $summaryLine);
            $row++;
        }

        if ($row > 2) {
            $sheet->getStyle('A2:A'.($row - 1))->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF4B5563'));
        }

        return $row + 1;
    }

    private function applyXlsxColumnHeader(Worksheet $sheet, int $row, int $columnCount, string $fillArgb = 'FFDBEAFE'): void
    {
        $lastColumn = $this->xlsxColumnLetter($columnCount);
        $range = "A{$row}:{$lastColumn}{$row}";

        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => $fillArgb],
            ],
            'borders' => ['allBorders' => $this->xlsxThinBorder()],
        ]);
        $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

        if ($columnCount > 1) {
            $sheet->getStyle("B{$row}:{$lastColumn}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }
    }

    private function applyXlsxSectionBanner(Worksheet $sheet, int $row, int $columnCount): void
    {
        $lastColumn = $this->xlsxColumnLetter($columnCount);
        $sheet->mergeCells("A{$row}:{$lastColumn}{$row}");
        $sheet->getStyle("A{$row}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFDBEAFE'],
            ],
        ]);
    }

    private function applyXlsxDataArea(
        Worksheet $sheet,
        int $startRow,
        int $endRow,
        int $columnCount,
        int $labelColumns = 1,
        bool $labelBold = false,
    ): void {
        if ($endRow < $startRow) {
            return;
        }

        $lastColumn = $this->xlsxColumnLetter($columnCount);
        $sheet->getStyle("A{$startRow}:{$lastColumn}{$endRow}")->applyFromArray([
            'borders' => ['allBorders' => $this->xlsxThinBorder()],
        ]);

        if ($labelBold) {
            $labelColumn = $this->xlsxColumnLetter($labelColumns);
            $sheet->getStyle("A{$startRow}:{$labelColumn}{$endRow}")->getFont()->setBold(true);
        }

        $sheet->getStyle("A{$startRow}:A{$endRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

        if ($columnCount > $labelColumns) {
            $this->applyXlsxCurrencyColumns($sheet, $labelColumns + 1, $columnCount, $startRow, $endRow);
        }
    }

    private function applyXlsxCurrencyColumns(
        Worksheet $sheet,
        int $startColumnIndex,
        int $endColumnIndex,
        int $startRow,
        int $endRow,
    ): void {
        $startColumn = $this->xlsxColumnLetter($startColumnIndex);
        $endColumn = $this->xlsxColumnLetter($endColumnIndex);
        $range = "{$startColumn}{$startRow}:{$endColumn}{$endRow}";

        $sheet->getStyle($range)->getNumberFormat()->setFormatCode($this->xlsxCurrencyFormat());
        $sheet->getStyle($range)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
    }

    private function applyXlsxTotalRow(Worksheet $sheet, int $row, int $columnCount, bool $grand = false): void
    {
        $lastColumn = $this->xlsxColumnLetter($columnCount);
        $borders = ['allBorders' => $this->xlsxThinBorder()];

        if ($grand) {
            $borders['top'] = [
                'borderStyle' => Border::BORDER_MEDIUM,
                'color' => ['argb' => 'FF93C5FD'],
            ];
        }

        $sheet->getStyle("A{$row}:{$lastColumn}{$row}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFDBEAFE'],
            ],
            'borders' => $borders,
        ]);
        $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

        if ($columnCount > 1) {
            $this->applyXlsxCurrencyColumns($sheet, 2, $columnCount, $row, $row);
        }
    }

    private function applyXlsxSubtotalRow(Worksheet $sheet, int $row, int $columnCount, string $fillArgb = 'FFDBEAFE'): void
    {
        $lastColumn = $this->xlsxColumnLetter($columnCount);
        $sheet->getStyle("A{$row}:{$lastColumn}{$row}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => $fillArgb],
            ],
            'borders' => ['allBorders' => $this->xlsxThinBorder()],
        ]);
        $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

        if ($columnCount > 1) {
            $this->applyXlsxCurrencyColumns($sheet, 2, $columnCount, $row, $row);
        }
    }

    private function applyXlsxFooterRow(Worksheet $sheet, int $row, int $columnCount): void
    {
        $lastColumn = $this->xlsxColumnLetter($columnCount);
        $sheet->getStyle("A{$row}:{$lastColumn}{$row}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFF9FAFB'],
            ],
            'borders' => ['allBorders' => $this->xlsxThinBorder()],
        ]);
        $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

        if ($columnCount > 1) {
            $this->applyXlsxCurrencyColumns($sheet, $columnCount, $columnCount, $row, $row);
        }
    }

    private function applyXlsxAverageRow(Worksheet $sheet, int $row, int $columnCount): void
    {
        $lastColumn = $this->xlsxColumnLetter($columnCount);
        $mergeUntil = $this->xlsxColumnLetter(max(1, $columnCount - 1));

        $sheet->getStyle("A{$row}:{$lastColumn}{$row}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFFFEDD5'],
            ],
            'borders' => ['allBorders' => $this->xlsxThinBorder()],
        ]);
        $sheet->getStyle("A{$row}:{$mergeUntil}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("{$lastColumn}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $this->applyXlsxCurrencyColumns($sheet, $columnCount, $columnCount, $row, $row);
    }

    private function applyXlsxColumnWidths(Worksheet $sheet, int $columnCount, float $firstWidth = 30, float $defaultWidth = 16): void
    {
        $sheet->getColumnDimension('A')->setWidth($firstWidth);

        for ($column = 2; $column <= $columnCount; $column++) {
            $sheet->getColumnDimension($this->xlsxColumnLetter($column))->setWidth($defaultWidth);
        }
    }

    private function applyXlsxStandardTable(
        Worksheet $sheet,
        int $headerRow,
        int $dataStartRow,
        int $dataEndRow,
        ?int $totalRow,
        int $columnCount,
        int $labelColumns = 1,
        bool $labelBold = false,
        bool $grandTotal = false,
        string $headerFill = 'FFDBEAFE',
    ): void {
        $this->applyXlsxColumnHeader($sheet, $headerRow, $columnCount, $headerFill);
        $this->applyXlsxDataArea($sheet, $dataStartRow, $dataEndRow, $columnCount, $labelColumns, $labelBold);

        if ($totalRow !== null) {
            $this->applyXlsxTotalRow($sheet, $totalRow, $columnCount, $grandTotal);
        }

        $this->applyXlsxColumnWidths($sheet, $columnCount);
    }

    private function applyMonthlySummarySheetStyles(
        Worksheet $sheet,
        int $headerRow,
        int $dataStartRow,
        int $dataEndRow,
        int $totalRow,
        int $averageRow,
        int $columnCount,
    ): void {
        $this->applyXlsxColumnHeader($sheet, $headerRow, $columnCount);
        $this->applyXlsxDataArea($sheet, $dataStartRow, $dataEndRow, $columnCount, 1, true);
        $this->applyXlsxTotalRow($sheet, $totalRow, $columnCount, true);
        $this->applyXlsxAverageRow($sheet, $averageRow, $columnCount);
        $this->applyXlsxColumnWidths($sheet, $columnCount);
    }

    public function byCostCenterExport(?string $bankAccountId = null): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $data = $this->byCostCenter($bankAccountId);
        $costCenterLabel = $this->resolveCostCenterLabel($bankAccountId);

        return $this->streamXlsx('relatorio-por-conta-bancaria.xlsx', 'Contas bancárias', function (Worksheet $sheet) use ($data, $costCenterLabel): void {
            $headerRow = $this->applyXlsxTitleBlock(
                $sheet,
                'Relatório por conta bancária',
                ["Conta bancária: {$costCenterLabel}"],
            );
            $columnCount = 5;

            $sheet->fromArray(['Conta bancária', 'Saldo inicial', 'Entradas', 'Saídas', 'Saldo'], null, "A{$headerRow}");

            $row = $headerRow + 1;
            $dataStartRow = $row;

            foreach ($data['rows'] as $item) {
                $sheet->fromArray([
                    $item['bank_account'],
                    $this->xlsxMoney($item['initial_balance']),
                    $this->xlsxMoney($item['income']),
                    $this->xlsxMoney($item['expense']),
                    $this->xlsxMoney($item['balance']),
                ], null, "A{$row}");
                $row++;
            }

            $this->applyXlsxStandardTable(
                $sheet,
                headerRow: $headerRow,
                dataStartRow: $dataStartRow,
                dataEndRow: max($dataStartRow, $row - 1),
                totalRow: null,
                columnCount: $columnCount,
                labelColumns: 1,
                labelBold: true,
            );
        });
    }

    public function cashFlowExport(?string $from = null, ?string $to = null, int $days = 30, ?string $bankAccountId = null, ?string $costCenterId = null): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $data = $this->cashFlow($from, $to, $days, $bankAccountId, $costCenterId);
        $fromLabel = Carbon::parse($data['realized']['from'])->format('d/m/Y');
        $toLabel = Carbon::parse($data['realized']['to'])->format('d/m/Y');
        $costCenterLabel = $this->resolveReportScopeLabel($bankAccountId, $costCenterId);

        return $this->streamXlsx('demonstrativo-fluxo-caixa.xlsx', 'Demonstrativo', function (Worksheet $sheet) use ($data, $fromLabel, $toLabel, $costCenterLabel, $days): void {
            $headerRow = $this->applyXlsxTitleBlock(
                $sheet,
                'Demonstrativo de fluxo de caixa',
                [
                    "Período: {$fromLabel} até {$toLabel}",
                    "Projeção: {$days} dias · Conta bancária: {$costCenterLabel}",
                ],
            );
            $columnCount = 6;

            $sheet->fromArray(['Conta bancária', 'Resultado realizado', 'Resultado projetado', 'Saldo final esperado', 'Entradas', 'Saídas'], null, "A{$headerRow}");

            $row = $headerRow + 1;
            $dataStartRow = $row;

            foreach ($data['groups'] as $group) {
                $sheet->fromArray([
                    $group['bank_account'],
                    $this->xlsxMoney($group['realized_net']),
                    $this->xlsxMoney($group['projected_net']),
                    $this->xlsxMoney($group['expected_final_balance']),
                    $this->xlsxMoney($group['total_in']),
                    $this->xlsxMoney($group['total_out']),
                ], null, "A{$row}");
                $row++;
            }

            $totalRow = $row + 1;
            $sheet->fromArray([
                'Total geral',
                $this->xlsxMoney($data['comparative']['realized_net']),
                $this->xlsxMoney($data['comparative']['projected_net']),
                $this->xlsxMoney($data['comparative']['expected_final_balance']),
                $this->xlsxMoney($data['realized']['total_in'] + $data['projected']['total_in']),
                $this->xlsxMoney($data['realized']['total_out'] + $data['projected']['total_out']),
            ], null, "A{$totalRow}");

            $this->applyXlsxStandardTable(
                $sheet,
                headerRow: $headerRow,
                dataStartRow: $dataStartRow,
                dataEndRow: max($dataStartRow, $row - 1),
                totalRow: $totalRow,
                columnCount: $columnCount,
                labelColumns: 1,
                labelBold: true,
                grandTotal: true,
            );
        });
    }
}
