import { useQuery } from '@tanstack/react-query'
import { queryKeys } from '@/shared/constants/query-keys'
import { reportsService } from '../services/reports.service'

type ReportScopeParams = {
  bank_account_id?: string
  cost_center_id?: string
}

export function useDailyReport(params: { date?: string } & ReportScopeParams) {
  return useQuery({
    queryKey: queryKeys.reports.daily(params),
    queryFn: () => reportsService.daily(params),
  })
}

export function useWeeklyReport(params: { from?: string; to?: string } & ReportScopeParams) {
  return useQuery({
    queryKey: queryKeys.reports.weekly(params),
    queryFn: () => reportsService.weekly(params),
  })
}

export function useProvisionReport(params: { from?: string; to?: string; days?: number } & ReportScopeParams) {
  return useQuery({
    queryKey: queryKeys.reports.provision(params),
    queryFn: () => reportsService.provision(params),
  })
}

export function useCategoryReport(params: { from?: string; to?: string; category_id?: string } & ReportScopeParams) {
  return useQuery({
    queryKey: queryKeys.reports.byCategory(params),
    queryFn: () => reportsService.byCategory(params),
  })
}

export function useMonthlySummaryReport(params: { from?: string; to?: string } & ReportScopeParams) {
  return useQuery({
    queryKey: queryKeys.reports.monthlySummary(params),
    queryFn: () => reportsService.monthlySummary(params),
  })
}

export function useBankAccountReport(params?: { bank_account_id?: string }) {
  return useQuery({
    queryKey: queryKeys.reports.byBankAccount(params ?? {}),
    queryFn: () => reportsService.byBankAccount(params),
  })
}

export function useCashFlowStatement(params: { from?: string; to?: string; days?: number } & ReportScopeParams) {
  return useQuery({
    queryKey: queryKeys.reports.cashFlow(params),
    queryFn: () => reportsService.cashFlow(params),
  })
}

export function usePayablesReport(params: { from?: string; to?: string } & ReportScopeParams) {
  return useQuery({
    queryKey: queryKeys.reports.payables(params),
    queryFn: () => reportsService.payables(params),
  })
}
