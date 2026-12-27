import { useState, type FormEvent } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { accountsApi } from '@/api'
import { useReadOnly } from '@/components/providers/ReadOnlyProvider'
import { Button } from '@/components/ui/button'
import {
    Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle,
} from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { formatAmount } from '@/lib/utils'
import type { Account, ApiError } from '@/types'

interface Props {
    account: Account
    onClose: () => void
}

export function BalanceAdjustmentDialog({ account, onClose }: Props) {
    const readOnly = useReadOnly()
    const client = useQueryClient()
    const [target, setTarget] = useState('')
    const [comment, setComment] = useState('')
    const { data, isError, isFetching, refetch } = useQuery({
        queryKey: ['accounts', account.id, 'adjustments'],
        queryFn: () => accountsApi.getAdjustments(account.id),
        refetchOnWindowFocus: false,
        refetchOnMount: 'always',
    })
    const decimals = account.currency?.decimals ?? 2
    const code = account.currency?.code ?? ''
    const money = (value: number) => formatAmount(value, decimals, code)
    const signed = (value: number) => (value > 0 ? '+' : '') + money(value)
    const difference = Number((Number(target) - (data?.balance ?? 0)).toFixed(8))

    const save = useMutation({
        mutationFn: (expected: number) => accountsApi.adjustBalance(account.id, {
            balance: target,
            expected_balance: expected,
            comment: comment.trim() || undefined,
        }),
        onSuccess: async () => {
            setTarget('')
            setComment('')
            toast.success('Balance adjusted')
            await Promise.all([
                client.invalidateQueries({ queryKey: ['accounts'] }),
                client.invalidateQueries({ queryKey: ['reports'] }),
            ])
        },
        onError: (error: ApiError) => {
            if (error.code === '409') client.invalidateQueries({ queryKey: ['accounts'] })
        },
    })

    function submit(event: FormEvent) {
        event.preventDefault()
        if (data && target && difference && !save.isPending && !isFetching) {
            save.mutate(data.balance)
        }
    }

    return (
        <Dialog open onOpenChange={open => { if (!open) onClose() }}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{readOnly ? 'Balance history' : 'Adjust balance'}</DialogTitle>
                    <DialogDescription>{account.name} · {code}</DialogDescription>
                </DialogHeader>
                {isError ? (
                    <Button variant="outline" onClick={() => refetch()}>Retry loading balance</Button>
                ) : !data ? (
                    <p className="text-sm text-muted-foreground">Loading balance…</p>
                ) : (
                    <>
                        <div className="rounded-lg bg-muted p-3 text-sm tabular-nums">
                            <div className="flex flex-wrap justify-between gap-1">
                                <span>Today · {data.date}</span>
                                <strong>{money(data.balance)}</strong>
                            </div>
                            {!isFetching && Math.abs(account.currentBalance - data.balance) >= 0.00000001 && (
                                <div className="mt-1 flex flex-wrap justify-between gap-1 text-muted-foreground">
                                    <span>Including future transactions</span>
                                    <span>{money(account.currentBalance)}</span>
                                </div>
                            )}
                        </div>
                        {!readOnly && (
                            <form className="grid gap-3" onSubmit={submit}>
                                <Label htmlFor="new-balance">New balance ({code})</Label>
                                <Input
                                    id="new-balance" type="number" inputMode="decimal" required disabled={save.isPending}
                                    min="0" step={10 ** -decimals} placeholder={data.balance.toFixed(decimals)}
                                    value={target} onChange={event => setTarget(event.target.value)}
                                />
                                <div className="flex justify-between text-sm" aria-live="polite">
                                    <span>Adjustment</span>
                                    <strong className="tabular-nums">{target ? signed(difference) : '—'}</strong>
                                </div>
                                <Label htmlFor="adjustment-comment">Comment (optional)</Label>
                                <Textarea
                                    id="adjustment-comment" rows={2} maxLength={500} disabled={save.isPending}
                                    value={comment} onChange={event => setComment(event.target.value)}
                                />
                                <p className="text-xs text-muted-foreground">
                                    This changes today's balance without adding income or expenses.
                                </p>
                                {save.isError && <p role="alert" className="text-sm text-destructive">{save.error.message}</p>}
                                <Button type="submit" disabled={!target || !difference || save.isPending || isFetching}>
                                    {save.isPending ? 'Saving…' : 'Save adjustment'}
                                </Button>
                            </form>
                        )}
                        <section className="grid gap-2 border-t pt-4 text-sm">
                            <h3 className="font-medium">Adjustment history</h3>
                            {!data.history.length && <p className="text-muted-foreground">No adjustments yet</p>}
                            <ul className="max-h-52 divide-y overflow-y-auto">
                                {data.history.map(entry => (
                                    <li key={entry.id} className="space-y-1 py-2 tabular-nums">
                                        <div className="flex flex-wrap justify-between gap-1">
                                            <time className="text-muted-foreground">{entry.createdAt}</time>
                                            <strong>{signed(entry.amount)}</strong>
                                        </div>
                                        <p>{money(entry.before)} → {money(entry.after)}</p>
                                        {entry.comment && <p className="whitespace-pre-wrap break-words text-muted-foreground">{entry.comment}</p>}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    </>
                )}
            </DialogContent>
        </Dialog>
    )
}
