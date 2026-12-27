import { useState } from 'react'
import { BalanceAdjustmentDialog } from '@/components/features/accounts/BalanceAdjustmentDialog'
import { ListPage } from '@/components/shared'
import { createAccountColumns } from '@/components/features/accounts'
import { useAccounts, useDeleteAccount } from '@/hooks'
import { useReadOnly } from '@/components/providers/ReadOnlyProvider'

export default function AccountsPage() {
    const { data: accounts, isLoading } = useAccounts({ exclude_debts: true })
    const deleteAccount = useDeleteAccount()
    const isReadOnly = useReadOnly()

    const [selectedId, setSelectedId] = useState<number | null>(null)
    const selected = accounts?.find(account => account.id === selectedId)
    const columns = createAccountColumns((id) => deleteAccount.mutate(id), setSelectedId, isReadOnly)

    return (
        <>
            <ListPage
                title="Accounts"
                description="Manage your bank accounts, cash and crypto wallets"
                createLink="/accounts/create"
                createLabel="New Account"
                data={accounts ?? []}
                columns={columns}
                isLoading={isLoading}
            />
            {selected && (
                <BalanceAdjustmentDialog account={selected} onClose={() => setSelectedId(null)} />
            )}
        </>
    )
}
