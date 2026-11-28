import { useMemo, useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import axios from '@/lib/axios';
import { Link, useParams } from 'react-router-dom';
import { formatCurrency } from '@/lib/currency';
import { Plus, Search, Pencil, Trash2, Eye, Star, Landmark, CreditCard, Link2 } from 'lucide-react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogFooter,
    DialogDescription,
} from '@/components/ui/dialog';
import { BankAccountForm, BankAccountFormValues } from '@/components/BankAccountForm';
import { Badge } from '@/components/ui/badge';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useAppDialogs } from '@/components/app-dialogs';

interface BankTransaction {
    id: number;
    bank_account_id?: number;
    booking_date: string;
    counterparty?: string | null;
    purpose?: string | null;
    amount: number;
    currency: string;
    status: 'unmatched' | 'matched' | 'ignored';
}

interface BankAccount {
    id: number;
    name: string;
    bank_name: string;
    iban: string;
    bic: string | null;
    account_number: string | null;
    bank_code: string | null;
    currency: string;
    balance: number | null;
    balance_formatted: string | null;
    statement_balance?: number | null;
    statement_date?: string | null;
    statement_source?: string | null;
    import_movements?: { currency: string; from: string; to: string; net: number }[];
    formatted_iban: string;
    type: 'checking' | 'savings' | 'credit_card';
    is_default: boolean;
    notes: string | null;
    sachkonto_code?: string;
    sachkonto_name?: string;
}

const accountTypeLabels: Record<string, string> = {
    checking: 'Girokonto',
    savings: 'Sparkonto',
    credit_card: 'Kreditkarte',
};

const accountTypeStyles: Record<string, string> = {
    checking: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400 border-blue-200 dark:border-blue-800',
    savings: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-400 border-emerald-200 dark:border-emerald-800',
    credit_card: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400 border-purple-200 dark:border-purple-800',
};

function bankAccountPayload({ statement_amount, statement_date, statement_source, ...data }: BankAccountFormValues) {
    const [euros, cents = ''] = (statement_amount || '').replace('-', '').split(/[.,]/);
    const magnitude = Number(euros) * 100 + Number(cents.padEnd(2, '0'));
    return { ...data, statement_balance: statement_amount ? (statement_amount.startsWith('-') ? -magnitude : magnitude) : null,
        statement_date: statement_date || null, statement_source: statement_source?.trim() || null };
}

function BankStatementSummary({ account }: { account: BankAccount }) {
    return <div className="space-y-1 text-xs text-muted-foreground">
        {account.import_movements?.map((movement) => (
            <p key={movement.currency}>
                Importierte Bewegung {movement.from} bis {movement.to}: {new Intl.NumberFormat('de-DE', {
                    style: 'currency', currency: movement.currency,
                }).format(movement.net / 100)}. Anfangssaldo des Imports unbekannt.
            </p>
        ))}
        {account.statement_balance != null && account.statement_date && account.statement_source && (
            <p>Bestätigter Auszugssaldo am {account.statement_date}: {new Intl.NumberFormat('de-DE', {
                style: 'currency', currency: account.currency,
            }).format(account.statement_balance / 100)}. Quelle: {account.statement_source}.</p>
        )}
    </div>;
}

export function BankAccountsList() {
    const { showNotice } = useAppDialogs();
    const { tenant } = useParams<{ tenant: string }>();
    const [isCreateOpen, setIsCreateOpen] = useState(false);
    const [editAccount, setEditAccount] = useState<BankAccount | null>(null);
    const [viewAccount, setViewAccount] = useState<BankAccount | null>(null);
    const [deleteAccount, setDeleteAccount] = useState<BankAccount | null>(null);
    const [search, setSearch] = useState('');
    const [transactionBankAccountFilter, setTransactionBankAccountFilter] = useState('all');
    const [transactionSort, setTransactionSort] = useState<'date_desc' | 'date_asc' | 'amount_desc' | 'amount_asc'>('date_desc');

    const queryClient = useQueryClient();

    const { data: bankTransactions, isLoading: isTransactionsLoading } = useQuery<BankTransaction[]>({
        queryKey: ['bank-transactions', 'bank-accounts-module'],
        queryFn: async () => {
            const { data } = await axios.get('/api/bank-transactions', { params: { per_page: 250 } });
            return data.data ?? data;
        },
    });

    const { data: accounts, isLoading } = useQuery<BankAccount[]>({
        queryKey: ['bank-accounts'],
        queryFn: async () => {
            const { data } = await axios.get('/api/bank-accounts');
            return data;
        },
    });

    const createMutation = useMutation({
        mutationFn: async (data: BankAccountFormValues) => {
            try {
                const { data: newAccount } = await axios.post('/api/bank-accounts', bankAccountPayload(data));
                return newAccount;
            } catch (error: any) {
                throw new Error(error.response?.data?.message || 'Fehler beim Erstellen');
            }
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['bank-accounts'] });
            setIsCreateOpen(false);
        },
        onError: (error: Error) => {
            showNotice(error.message);
        },
    });

    const updateMutation = useMutation({
        mutationFn: async (data: BankAccountFormValues) => {
            if (!editAccount) return;
            try {
                const { data: updatedAccount } = await axios.put(`/api/bank-accounts/${editAccount.id}`, bankAccountPayload(data));
                return updatedAccount;
            } catch (error: any) {
                throw new Error('Fehler beim Aktualisieren');
            }
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['bank-accounts'] });
            setEditAccount(null);
        },
    });

    const deleteMutation = useMutation({
        mutationFn: async (id: number) => {
            try {
                const { data } = await axios.delete(`/api/bank-accounts/${id}`);
                return data;
            } catch (error: any) {
                const errorMsg = error.response?.data?.error || 'Fehler beim Löschen';
                throw new Error(errorMsg);
            }
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['bank-accounts'] });
            setDeleteAccount(null);
        },
        onError: (error: Error) => {
            showNotice(error.message);
            setDeleteAccount(null);
        }
    });

    const setDefaultMutation = useMutation({
        mutationFn: async (id: number) => {
            const { data } = await axios.post(`/api/bank-accounts/${id}/set-default`);
            return data;
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['bank-accounts'] });
        },
    });

    // Filter accounts based on search
    const bankAccountNameById = useMemo(() => {
        return new Map((accounts || []).map((account) => [account.id, account.name]));
    }, [accounts]);

    const visibleBankTransactions = useMemo(() => {
        return (bankTransactions || [])
            .filter((transaction) => {
                if (transactionBankAccountFilter !== 'all' && String(transaction.bank_account_id) !== transactionBankAccountFilter) {
                    return false;
                }
                if (!search) return true;
                const value = `${transaction.counterparty || ''} ${transaction.purpose || ''} ${bankAccountNameById.get(transaction.bank_account_id || 0) || ''}`.toLowerCase();
                return value.includes(search.toLowerCase());
            })
            .sort((a, b) => {
                if (transactionSort === 'date_asc') return new Date(a.booking_date).getTime() - new Date(b.booking_date).getTime();
                if (transactionSort === 'amount_desc') return Math.abs(b.amount) - Math.abs(a.amount);
                if (transactionSort === 'amount_asc') return Math.abs(a.amount) - Math.abs(b.amount);
                return new Date(b.booking_date).getTime() - new Date(a.booking_date).getTime();
            });
    }, [bankTransactions, bankAccountNameById, search, transactionBankAccountFilter, transactionSort]);

    const viewAccountTransactions = viewAccount
        ? (bankTransactions || [])
            .filter((transaction) => transaction.bank_account_id === viewAccount.id)
            .sort((a, b) => new Date(b.booking_date).getTime() - new Date(a.booking_date).getTime())
        : [];

    const filteredAccounts = accounts?.filter((account) => {
        const matchesSearch = search === '' ||
            account.name.toLowerCase().includes(search.toLowerCase()) ||
            account.bank_name.toLowerCase().includes(search.toLowerCase()) ||
            account.iban.toLowerCase().includes(search.toLowerCase());
        return matchesSearch;
    });

    return (
        <div className="space-y-6">
            {/* Header */}
            <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div>
                    <h1 className="text-3xl font-bold tracking-tight text-slate-900 dark:text-slate-100">Bank Konten</h1>
                    <p className="text-slate-500 dark:text-slate-400">Ihre Bankkonten verwalten</p>
                </div>

                <Button
                    className="w-full sm:w-auto shadow-lg shadow-emerald-500/20 hover:shadow-emerald-500/30 transition-all duration-300 bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-700 hover:to-teal-700 text-white gap-2 font-semibold"
                    onClick={() => setIsCreateOpen(true)}
                >
                    <Plus className="w-4 h-4" />
                    Neues Konto
                </Button>
            </div>

            {/* Search */}
            <div className="flex items-center gap-4">
                <div className="relative flex-1 max-w-sm">
                    <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
                    <Input
                        type="text"
                        placeholder="Suche nach Name, Bank oder IBAN..."
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        className="pl-9 bg-white dark:bg-slate-950 border-slate-200 dark:border-slate-800"
                    />
                </div>
            </div>

            {/* List */}
            <div className="grid gap-6 md:grid-cols-2 lg:grid-cols-3">
                {isLoading ? (
                    <div className="col-span-full p-12 flex justify-center">
                        <div className="animate-pulse flex flex-col items-center">
                            <div className="h-12 w-12 bg-slate-200 dark:bg-slate-800 rounded-full mb-4"></div>
                            <div className="h-4 w-48 bg-slate-200 dark:bg-slate-800 rounded"></div>
                        </div>
                    </div>
                ) : filteredAccounts?.length === 0 ? (
                    <div className="col-span-full p-12 text-center text-slate-500 dark:text-slate-400">
                        <div className="w-16 h-16 bg-slate-100 dark:bg-slate-800/50 rounded-full flex items-center justify-center mx-auto mb-4">
                            <Landmark className="w-8 h-8 text-slate-400 dark:text-slate-500" />
                        </div>
                        <h3 className="text-lg font-medium text-slate-900 dark:text-slate-100 mb-1">Keine Bankkonten gefunden</h3>
                        <p className="mb-6">Erstellen Sie Ihr erstes Bankkonto.</p>
                        <Button variant="outline" onClick={() => setIsCreateOpen(true)}>Neues Konto erstellen</Button>
                    </div>
                ) : (
                    filteredAccounts?.map((account) => (
                        <Card key={account.id} className={`relative shadow-sm border-none backdrop-blur-sm overflow-hidden group hover:shadow-lg transition-all duration-300 ${account.is_default ? 'ring-2 ring-emerald-500 bg-emerald-50/50 dark:bg-emerald-950/20' : 'bg-white/50 dark:bg-slate-900/50'}`}>
                            <CardHeader className="pb-3">
                                <div className="flex items-start justify-between">
                                    <div className="flex items-center gap-3">
                                        <div className={`h-12 w-12 rounded-xl flex items-center justify-center ${account.type === 'checking' ? 'bg-blue-100 dark:bg-blue-900/30' : account.type === 'savings' ? 'bg-emerald-100 dark:bg-emerald-900/30' : 'bg-purple-100 dark:bg-purple-900/30'}`}>
                                            {account.type === 'credit_card' ? (
                                                <CreditCard className="w-6 h-6 text-purple-600 dark:text-purple-400" />
                                            ) : (
                                                <Landmark className={`w-6 h-6 ${account.type === 'checking' ? 'text-blue-600 dark:text-blue-400' : 'text-emerald-600 dark:text-emerald-400'}`} />
                                            )}
                                        </div>
                                        <div>
                                            <CardTitle className="text-lg mb-1">{account.name}</CardTitle>
                                            <p className="text-sm text-slate-500 dark:text-slate-400">{account.bank_name}</p>
                                        </div>
                                    </div>
                                    {account.is_default && (
                                        <Badge className="bg-emerald-100 text-emerald-800 dark:bg-emerald-900/30 dark:text-emerald-400 border-emerald-200 dark:border-emerald-800">
                                            <Star className="w-3 h-3 mr-1 fill-current" />
                                            Standard
                                        </Badge>
                                    )}
                                </div>
                            </CardHeader>
                            <CardContent className="space-y-3">
                                <div>
                                    <p className="text-xs text-slate-500 dark:text-slate-400 mb-1">IBAN</p>
                                    <p className="font-mono text-sm">{account.formatted_iban}</p>
                                </div>
                                <div className="flex items-center gap-2 flex-wrap">
                                    <Badge variant="outline" className={accountTypeStyles[account.type]}>
                                        {accountTypeLabels[account.type]}
                                    </Badge>
                                    {account.sachkonto_code && (
                                        <Badge variant="outline" className="bg-indigo-50 text-indigo-700 border-indigo-200 dark:bg-indigo-900/30 dark:text-indigo-400 dark:border-indigo-800">
                                            Konto {account.sachkonto_code}
                                        </Badge>
                                    )}
                                </div>
                                <div className="flex items-center justify-between pt-2 border-t border-slate-100 dark:border-slate-800">
                                    <div>
                                        <p className="text-xs text-slate-500 dark:text-slate-400">Buchsaldo</p>
                                        <p className={`text-lg font-bold ${(account.balance ?? 0) >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400'}`}>
                                            {account.balance_formatted ?? 'Kein Sachkonto'}
                                        </p>
                                        <BankStatementSummary account={account} />
                                    </div>
                                    <div className="flex gap-1 opacity-0 group-hover:opacity-100 transition-opacity">
                                        {!account.is_default && (
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                className="h-8 w-8 text-slate-500 hover:text-emerald-600 hover:bg-emerald-50 dark:hover:bg-emerald-900/20"
                                                onClick={() => setDefaultMutation.mutate(account.id)}
                                                title="Als Standard festlegen"
                                            >
                                                <Star className="w-4 h-4" />
                                            </Button>
                                        )}
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="h-8 w-8 text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200"
                                            onClick={() => setViewAccount(account)}
                                            title="Ansehen"
                                        >
                                            <Eye className="w-4 h-4" />
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="h-8 w-8 text-slate-500 hover:text-blue-600 hover:bg-blue-50 dark:hover:bg-blue-900/20"
                                            onClick={() => setEditAccount(account)}
                                            title="Bearbeiten"
                                        >
                                            <Pencil className="w-4 h-4" />
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="h-8 w-8 text-slate-500 hover:text-rose-600 hover:bg-rose-50 dark:hover:bg-rose-900/20"
                                            onClick={() => setDeleteAccount(account)}
                                            title="Löschen"
                                        >
                                            <Trash2 className="w-4 h-4" />
                                        </Button>
                                    </div>
                                </div>
                            </CardContent>
                        </Card>
                    ))
                )}
            </div>


            <div className="rounded-lg border bg-white/70 dark:bg-slate-900/70 overflow-hidden">
                <div className="flex flex-col gap-3 border-b border-slate-200 px-4 py-3 dark:border-slate-800 lg:flex-row lg:items-center lg:justify-between">
                    <div>
                        <h2 className="text-lg font-semibold text-slate-900 dark:text-slate-100">Importierte Umsätze</h2>
                        <p className="text-sm text-slate-500 dark:text-slate-400">Alle aus CSV importierten Bankumsätze kontoübergreifend.</p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Select value={transactionBankAccountFilter} onValueChange={setTransactionBankAccountFilter}>
                            <SelectTrigger className="w-48"><SelectValue placeholder="Bankkonto" /></SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">Alle Bankkonten</SelectItem>
                                {(accounts || []).map((account) => <SelectItem key={account.id} value={String(account.id)}>{account.name}</SelectItem>)}
                            </SelectContent>
                        </Select>
                        <Select value={transactionSort} onValueChange={(value: any) => setTransactionSort(value)}>
                            <SelectTrigger className="w-44"><SelectValue placeholder="Sortierung" /></SelectTrigger>
                            <SelectContent>
                                <SelectItem value="date_desc">Datum neueste</SelectItem>
                                <SelectItem value="date_asc">Datum älteste</SelectItem>
                                <SelectItem value="amount_desc">Betrag absteigend</SelectItem>
                                <SelectItem value="amount_asc">Betrag aufsteigend</SelectItem>
                            </SelectContent>
                        </Select>
                        {tenant && (
                            <Link to={`/${tenant}/banking`}>
                                <Button variant="outline" size="sm">
                                    <Link2 className="mr-2 h-4 w-4" />
                                    Zum Bankabgleich
                                </Button>
                            </Link>
                        )}
                    </div>
                </div>
                <div className="overflow-x-auto">
                    <Table className="min-w-[900px]">
                        <TableHeader>
                            <TableRow>
                                <TableHead className="w-12">#</TableHead>
                                <TableHead>Bankkonto</TableHead>
                                <TableHead>Datum</TableHead>
                                <TableHead>Gegenpartei</TableHead>
                                <TableHead>Verwendungszweck</TableHead>
                                <TableHead className="text-right">Betrag</TableHead>
                                <TableHead>Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {isTransactionsLoading ? (
                                <TableRow><TableCell colSpan={7} className="py-8 text-center text-slate-500">Umsätze werden geladen...</TableCell></TableRow>
                            ) : visibleBankTransactions.length === 0 ? (
                                <TableRow><TableCell colSpan={7} className="py-8 text-center text-slate-500">Noch keine importierten Umsätze vorhanden.</TableCell></TableRow>
                            ) : (
                                visibleBankTransactions.map((transaction, index) => (
                                    <TableRow key={transaction.id}>
                                        <TableCell className="text-slate-500">{index + 1}</TableCell>
                                        <TableCell>{bankAccountNameById.get(transaction.bank_account_id || 0) || '-'}</TableCell>
                                        <TableCell>{new Date(transaction.booking_date).toLocaleDateString('de-DE')}</TableCell>
                                        <TableCell className="max-w-[220px] truncate">{transaction.counterparty || '-'}</TableCell>
                                        <TableCell className="max-w-[320px] truncate">{transaction.purpose || '-'}</TableCell>
                                        <TableCell className={`text-right font-semibold ${transaction.amount < 0 ? 'text-rose-600' : 'text-emerald-600'}`}>{formatCurrency(transaction.amount / 100)}</TableCell>
                                        <TableCell><Badge variant={transaction.status === 'matched' ? 'default' : transaction.status === 'ignored' ? 'secondary' : 'outline'}>{transaction.status === 'matched' ? 'Zugeordnet' : transaction.status === 'ignored' ? 'Ignoriert' : 'Offen'}</Badge></TableCell>
                                    </TableRow>
                                ))
                            )}
                        </TableBody>
                    </Table>
                </div>
            </div>

            {/* Create Dialog */}
            <Dialog open={isCreateOpen} onOpenChange={setIsCreateOpen}>
                <DialogContent className="sm:max-w-[600px] max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Neues Bankkonto erstellen</DialogTitle>
                    </DialogHeader>
                    <BankAccountForm
                        onSubmit={(data) => createMutation.mutate(data)}
                        isSubmitting={createMutation.isPending}
                    />
                </DialogContent>
            </Dialog>

            {/* Edit Dialog */}
            <Dialog open={!!editAccount} onOpenChange={(open) => !open && setEditAccount(null)}>
                <DialogContent className="sm:max-w-[600px] max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Bankkonto bearbeiten</DialogTitle>
                    </DialogHeader>
                    {editAccount && (
                        <BankAccountForm
                            defaultValues={{
                                name: editAccount.name,
                                bank_name: editAccount.bank_name,
                                iban: editAccount.iban,
                                bic: editAccount.bic || '',
                                account_number: editAccount.account_number || '',
                                bank_code: editAccount.bank_code || '',
                                currency: editAccount.currency,
                                type: editAccount.type,
                                is_default: editAccount.is_default,
                                notes: editAccount.notes || '',
                                statement_amount: editAccount.statement_balance == null ? '' : (editAccount.statement_balance / 100).toFixed(2),
                                statement_date: editAccount.statement_date || '',
                                statement_source: editAccount.statement_source || '',
                            }}
                            onSubmit={(data) => updateMutation.mutate(data)}
                            isSubmitting={updateMutation.isPending}
                        />
                    )}
                </DialogContent>
            </Dialog>

            {/* View Dialog */}
            <Dialog open={!!viewAccount} onOpenChange={(open) => !open && setViewAccount(null)}>
                <DialogContent className="sm:max-w-[500px]">
                    <DialogHeader>
                        <DialogTitle>Bankkonto Details</DialogTitle>
                    </DialogHeader>
                    {viewAccount && (
                        <div className="space-y-4">
                            <div className="grid grid-cols-2 gap-4">
                                <div className="col-span-2">
                                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400">Name</label>
                                    <div className="font-medium text-slate-900 dark:text-slate-100">{viewAccount.name}</div>
                                </div>
                                <div className="col-span-2">
                                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400">Bank</label>
                                    <div>{viewAccount.bank_name}</div>
                                </div>
                                <div className="col-span-2">
                                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400">IBAN</label>
                                    <div className="font-mono text-sm">{viewAccount.formatted_iban}</div>
                                </div>
                                {viewAccount.bic && (
                                    <div>
                                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">BIC</label>
                                        <div className="font-mono text-sm">{viewAccount.bic}</div>
                                    </div>
                                )}
                                <div>
                                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400">Kontoart</label>
                                    <div>{accountTypeLabels[viewAccount.type]}</div>
                                </div>
                                <div>
                                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400">Währung</label>
                                    <div>{viewAccount.currency}</div>
                                </div>
                                <div>
                                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400">Buchsaldo</label>
                                    <div className="font-bold">{viewAccount.balance_formatted ?? 'Kein Sachkonto'}</div>
                                    <BankStatementSummary account={viewAccount} />
                                </div>
                                {viewAccount.notes && (
                                    <div className="col-span-2">
                                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">Notizen</label>
                                        <div className="whitespace-pre-wrap text-sm bg-slate-50 dark:bg-slate-900 p-2 rounded">{viewAccount.notes}</div>
                                    </div>
                                )}
                            </div>
                            <div className="border-t border-slate-200 dark:border-slate-800 pt-4">
                                <h3 className="text-sm font-semibold text-slate-900 dark:text-slate-100">Importierte Umsätze</h3>
                                <div className="mt-2 max-h-64 overflow-auto rounded-md border">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>Datum</TableHead>
                                                <TableHead>Gegenpartei</TableHead>
                                                <TableHead className="text-right">Betrag</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {viewAccountTransactions.length === 0 ? (
                                                <TableRow><TableCell colSpan={3} className="text-center text-slate-500">Keine importierten Umsätze.</TableCell></TableRow>
                                            ) : (
                                                viewAccountTransactions.map((transaction) => (
                                                    <TableRow key={transaction.id}>
                                                        <TableCell>{new Date(transaction.booking_date).toLocaleDateString('de-DE')}</TableCell>
                                                        <TableCell className="max-w-[180px] truncate">{transaction.counterparty || transaction.purpose || '-'}</TableCell>
                                                        <TableCell className={`text-right font-semibold ${transaction.amount < 0 ? 'text-rose-600' : 'text-emerald-600'}`}>{formatCurrency(transaction.amount / 100)}</TableCell>
                                                    </TableRow>
                                                ))
                                            )}
                                        </TableBody>
                                    </Table>
                                </div>
                            </div>
                            <DialogFooter>
                                <Button variant="outline" onClick={() => setViewAccount(null)}>Schließen</Button>
                            </DialogFooter>
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            {/* Delete Confirmation Dialog */}
            <Dialog open={!!deleteAccount} onOpenChange={(open) => !open && setDeleteAccount(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Bankkonto löschen?</DialogTitle>
                        <DialogDescription>
                            Möchten Sie das Bankkonto "{deleteAccount?.name}" wirklich löschen?
                            Diese Aktion kann nicht rückgängig gemacht werden.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setDeleteAccount(null)}>Abbrechen</Button>
                        <Button
                            variant="destructive"
                            onClick={() => deleteAccount && deleteMutation.mutate(deleteAccount.id)}
                            disabled={deleteMutation.isPending}
                        >
                            {deleteMutation.isPending ? 'Löscht...' : 'Löschen'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
