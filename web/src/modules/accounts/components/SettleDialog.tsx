import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Button, Form, Modal, TextField } from '@/shared/design-system'
import { formatCurrency, toLocalIsoDate } from '@/shared/utils/format'
import type { Account } from '@/shared/types/models'
import { isApiError } from '@/shared/api/errors'
import { applyApiErrorsToForm } from '@/shared/utils/forms'
import { toast } from '@/shared/stores/toast.store'

const settleSchema = z.object({
  value: z.string().refine((v) => v !== '' && Number(v) > 0, 'Informe um valor liquidado válido'),
  settled_at: z.string(),
  method: z.string(),
})

type SettleFormValues = z.infer<typeof settleSchema>

export function SettleDialog({
  account,
  open,
  submitting,
  onClose,
  onConfirm,
}: {
  account: Account | null
  open: boolean
  submitting: boolean
  onClose: () => void
  onConfirm: (payload: { value: number; settled_at: string; method: string | null }) => void
}) {
  const form = useForm<SettleFormValues>({
    resolver: zodResolver(settleSchema),
    defaultValues: {
      value: account ? String(account.remaining_amount) : '',
      settled_at: toLocalIsoDate(),
      method: '',
    },
    values: account
      ? {
          value: String(account.remaining_amount),
          settled_at: toLocalIsoDate(),
          method: '',
        }
      : undefined,
  })

  const watchedValue = Number(form.watch('value') || 0)
  const settledDifference = account ? Math.round((watchedValue - account.remaining_amount) * 100) / 100 : 0

  const handleSubmit = async (values: SettleFormValues) => {
    try {
      await onConfirm({ value: Number(values.value), settled_at: values.settled_at, method: values.method || null })
    } catch (error) {
      if (!isApiError(error)) {
        toast.error('Não foi possível registrar a baixa', 'Tente novamente em instantes.')
        return
      }

      if (error.status === 422) {
        const formFields = Object.keys(form.getValues())
        const fieldErrors = Object.fromEntries(
          Object.entries(error.fieldErrors).filter(([field]) => formFields.includes(field)),
        )
        const otherMessages = Object.entries(error.fieldErrors)
          .filter(([field]) => !formFields.includes(field))
          .flatMap(([, messages]) => messages)

        applyApiErrorsToForm(form, { ...error, fieldErrors })

        if (otherMessages.length > 0) {
          toast.error('Não foi possível registrar a baixa', otherMessages[0])
        }
        return
      }

      if (![401, 403].includes(error.status) && error.status < 500) {
        toast.error('Não foi possível registrar a baixa', error.message)
      }
    }
  }

  return (
    <Modal open={open} onClose={onClose} title="Registrar baixa">
      {account && (
        <Form form={form} onSubmit={handleSubmit} className="space-y-4">
          <div className="rounded-lg bg-surface-2/60 p-3 text-sm">
            <p className="font-medium text-foreground">{account.description}</p>
            <p className="mt-1 text-muted">
              Valor original: {formatCurrency(account.value)} · Restante: {formatCurrency(account.remaining_amount)}
            </p>
          </div>

          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-1">
              <TextField name="value" label="Valor liquidado" type="number" step="0.01" min="0" required />
              {settledDifference > 0.004 && (
                <p className="text-[13px] text-warning">
                  {formatCurrency(settledDifference)} acima do restante (juros, multa etc.)
                </p>
              )}
            </div>
            <TextField name="settled_at" label="Data da baixa" type="date" required />
            <TextField name="method" label="Forma de pagamento" placeholder="Ex.: Pix, boleto..." className="sm:col-span-2" />
          </div>

          <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            <Button variant="secondary" onClick={onClose}>
              Cancelar
            </Button>
            <Button type="submit" loading={submitting}>
              Confirmar baixa
            </Button>
          </div>
        </Form>
      )}
    </Modal>
  )
}
