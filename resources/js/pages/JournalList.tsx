import { useMemo, useState, useEffect } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Link, useParams } from 'react-router-dom';
import axios from '@/lib/axios';
import { ProjectSelector } from '@/components/ProjectSelector';
import { CostCenterSelector } from '@/components/CostCenterSelector';
import { format, startOfMonth, endOfMonth, subMonths } from 'date-fns';
import { Plus, Eye, Lock, RotateCcw, CheckCircle2, AlertCircle, FileText, Calendar, Search, Paperclip, Download, CalendarClock, ShieldAlert } from 'lucide-react';
import { DateRangeSelector } from '@/components/reports/DateRangeSelector';
import { Card, CardContent, CardHeader } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
    DialogFooter,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useAppDialogs } from '@/components/app-dialogs';

interface JournalEntry {
    id: number;
    booking_date: string;
    description: string;
    status: 'draft' | 'posted' | 'cancelled' | 'discarded';
    locked_at: string | null;
    journal_number?: string | null;
    lines?: JournalEntryLine[];
    beleg?: {
        id: number;
        document_number: string;
        title: string;
        file_path: string | null;
        file_name: string | null;
    };
}

interface LockStatus {
    books_locked_until: string | null;
    open_drafts_count: number;
    oldest_open_draft_date: string | null;
    gobd_deadline_exceeded: boolean;
}

// ... (rest of imports and interfaces)



interface JournalEntryLine {
    id: number;
    account_id: number;
    type: 'debit' | 'credit';
    amount: number;
    account?: {
        id: number;
        code: string;
        name: string;
    };
}

const statusLabels = {
    draft: 'Entwurf',
    posted: 'Gebucht',
    cancelled: 'Storniert',
    discarded: 'Verworfen',
};

const statusVariants: Record<string, "default" | "secondary" | "destructive" | "outline" | "success" | "warning"> = {
    draft: 'warning',
    posted: 'success',
    cancelled: 'destructive',
    discarded: 'secondary',
};

export function JournalList() {
    const { confirmAction, showNotice } = useAppDialogs();
    const { data: currentUser } = useQuery<{ roles?: { name: string }[] }>({
        queryKey: ['currentUser'],
        queryFn: async () => (await axios.get('/api/user')).data.user,
    });
    const canDiscardDraft = currentUser?.roles?.some(({ name }) => name === 'owner' || name === 'buchhalter');
    const [statusFilter, setStatusFilter] = useState<'all' | 'draft' | 'posted'>('all');
    const [searchQuery, setSearchQuery] = useState('');
    const { tenant } = useParams();
    const [dateRange, setDateRange] = useState<{ from: Date; to: Date }>({
        from: startOfMonth(subMonths(new Date(), 12)),
        to: endOfMonth(new Date())
    });
    const [selectedBooking, setSelectedBooking] = useState<JournalEntry | null>(null);
    const queryClient = useQueryClient();

    // SPEC-08: Kostenzuordnung einer Buchung ändern/zuordnen/entfernen.
    const [dimProject, setDimProject] = useState<string | undefined>();
    const [dimCostCenter, setDimCostCenter] = useState<string | undefined>();
    const { data: settings } = useQuery({
        queryKey: ['settings'],
        queryFn: async () => (await axios.get('/api/settings')).data,
    });
    const { data: projectsForDim } = useQuery<any[]>({
        queryKey: ['projects', 'active'],
        queryFn: async () => (await axios.get('/api/projects', { params: { status: 'active' } })).data,
        enabled: !!settings?.module_projects_enabled,
    });
    // Beim Öffnen der Detailansicht die aktuelle Zuordnung vorbelegen.
    useEffect(() => {
        const firstLine: any = selectedBooking?.lines?.[0];
        const co = firstLine?.cost_object;
        setDimProject(co?.project?.id ? String(co.project.id) : undefined);
        setDimCostCenter(firstLine?.cost_center_id ? String(firstLine.cost_center_id) : undefined);
    }, [selectedBooking?.id]);

    const [dimSaved, setDimSaved] = useState(false);
    const updateDimsMutation = useMutation({
        mutationFn: async () => {
            const projectId = dimProject ? Number(projectsForDim?.find((p) => String(p.id) === dimProject)?.id) : null;
            return (await axios.patch(`/api/bookings/${selectedBooking!.id}/dimensions`, {
                project_id: projectId,
                cost_center_id: dimCostCenter ? Number(dimCostCenter) : null,
            })).data;
        },
        onSuccess: (data) => {
            queryClient.invalidateQueries({ queryKey: ['bookings'] });
            setSelectedBooking(data);
            setDimSaved(true);
            window.setTimeout(() => setDimSaved(false), 2500);
        },
        onError: (e: any) => showNotice(e?.response?.data?.error ?? 'Zuordnung konnte nicht gespeichert werden.'),
    });

    // SPEC-05 (Teil B): Standard-Vorschlag für "Zeitraum festschreiben" ist der
    // letzte Tag des Vormonats.
    const defaultLockUntilDate = format(endOfMonth(subMonths(new Date(), 1)), 'yyyy-MM-dd');
    const [showLockPeriodDialog, setShowLockPeriodDialog] = useState(false);
    const [lockUntilDate, setLockUntilDate] = useState(defaultLockUntilDate);

    const { data: bookings, isLoading } = useQuery<{ data: JournalEntry[] }>({
        queryKey: ['bookings', statusFilter, searchQuery, dateRange],
        queryFn: async () => {
            const params = new URLSearchParams();
            if (statusFilter !== 'all') params.append('status', statusFilter);
            if (searchQuery) params.append('search', searchQuery);
            params.append('from_date', format(dateRange.from, 'yyyy-MM-dd'));
            params.append('to_date', format(dateRange.to, 'yyyy-MM-dd'));

            const { data } = await axios.get(`/api/bookings?${params.toString()}`);
            return data;
        },
    });

    // SPEC-05 (Teil B): Status für Banner + Dialog (books_locked_until, offene
    // Entwürfe, GoBD-Frist).
    const { data: lockStatus } = useQuery<LockStatus>({
        queryKey: ['bookings', 'lock-status'],
        queryFn: async () => {
            const { data } = await axios.get('/api/bookings/lock-status');
            return data;
        },
    });

    // Alle offenen Entwürfe (unabhängig vom Datumsfilter der Liste oben) für die
    // "Anzahl betroffener Entwürfe"-Anzeige im Festschreibungs-Dialog.
    const { data: allDraftsResponse } = useQuery<{ data: JournalEntry[] }>({
        queryKey: ['bookings', 'all-drafts-for-lock-period'],
        queryFn: async () => {
            const { data } = await axios.get('/api/bookings?status=draft');
            return data;
        },
        enabled: showLockPeriodDialog,
    });

    const affectedDraftsCount = useMemo(() => {
        const drafts = allDraftsResponse?.data ?? [];
        if (!lockUntilDate) return 0;
        return drafts.filter((d) => d.booking_date <= lockUntilDate).length;
    }, [allDraftsResponse, lockUntilDate]);

    const lockPeriodMutation = useMutation({
        mutationFn: async (untilDate: string) => {
            const { data } = await axios.post('/api/bookings/lock-period', { until_date: untilDate });
            return data;
        },
        onSuccess: (data: { locked_count: number; books_locked_until: string }) => {
            queryClient.invalidateQueries({ queryKey: ['bookings'] });
            setShowLockPeriodDialog(false);
            showNotice(`✅ Zeitraum bis ${formatDate(data.books_locked_until)} festgeschrieben. ${data.locked_count} Buchung(en) festgeschrieben.`);
        },
        onError: (error: any) => {
            const message = error.response?.data?.error || error.message;
            showNotice('❌ Fehler beim Festschreiben: ' + message);
        },
    });

    const lockMutation = useMutation({
        mutationFn: async (id: number) => {
            const { data } = await axios.post(`/api/bookings/${id}/lock`);
            return data;
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['bookings'] });
            showNotice('✅ Buchung erfolgreich gebucht!');
        },
        onError: (error: Error) => {
            showNotice('❌ Fehler: ' + error.message);
        },
    });

    const reverseMutation = useMutation({
        mutationFn: async (id: number) => {
            const { data } = await axios.post(`/api/bookings/${id}/reverse`);
            return data;
        },
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['bookings'] });
            setSelectedBooking(null);
            showNotice('✅ Stornobuchung erfolgreich erstellt!');
        },
        onError: (error: Error) => {
            showNotice('❌ Fehler: ' + error.message);
        },
    });

    const discardMutation = useMutation({
        mutationFn: (id: number) => axios.post(`/api/bookings/${id}/discard`),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['bookings'] });
            setSelectedBooking(null);
            showNotice('Entwurf verworfen.');
        },
        onError: (error: any) => showNotice(error.response?.data?.error || error.message),
    });

    const handleDiscard = async (booking: JournalEntry) => {
        if (await confirmAction(`Entwurf #${booking.id} „${booking.description}“ verwerfen?`, { label: 'Entwurf verwerfen', destructive: true })) {
            discardMutation.mutate(booking.id);
        }
    };

    const handleLock = async (id: number) => {
        if (await confirmAction('⚠️ Buchung wirklich buchen?\n\nNach dem Buchen (GoBD-Konformität):\n- Buchung kann nicht mehr geändert werden\n- Nur Stornierung möglich', { label: 'Buchen' })) {
            lockMutation.mutate(id);
        }
    };

    const handleReverse = async (booking: JournalEntry) => {
        // Check if already cancelled
        if (booking.status === 'cancelled') {
            showNotice('❌ Diese Buchung wurde bereits storniert.');
            return;
        }

        if (await confirmAction(`⚠️ Buchung "${booking.description}" wirklich stornieren?\n\nDies erstellt eine Gegenbuchung.`, { label: 'Stornieren', destructive: true })) {
            reverseMutation.mutate(booking.id);
        }
    };

    const viewDetails = async (id: number) => {
        const { data } = await axios.get(`/api/bookings/${id}`);
        setSelectedBooking(data);
    };

    const formatDate = (dateString: string) => {
        return new Date(dateString).toLocaleDateString('de-DE', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
        });
    };

    const formatCurrency = (amount: number) => {
        return new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' }).format(amount / 100);
    };

    const calculateAmount = (lines: JournalEntryLine[] = []) => {
        return lines
            .filter(l => l.type === 'debit')
            .reduce((sum, l) => sum + l.amount, 0);
    };

    const bookingsList = bookings?.data || [];

    // Calculate stats from filtered bookingsList (reactive to search and filters)
    const filteredCount = bookingsList.length;
    const draftCount = bookingsList.filter((b) => b.status === 'draft').length;
    const postedCount = bookingsList.filter((b) => b.status === 'posted').length;

    return (
        <div className="space-y-8 p-1">
            {/* Header */}
            <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
                <div>
                    <h1 className="text-3xl font-bold tracking-tight text-slate-900 dark:text-slate-100">Journal</h1>
                    <p className="text-slate-500 dark:text-slate-400">Alle Buchungen verwalten (GoBD-konform)</p>
                </div>
                <div className="flex items-center gap-3">
                    <Button
                        variant="outline"
                        onClick={() => {
                            setLockUntilDate(defaultLockUntilDate);
                            setShowLockPeriodDialog(true);
                        }}
                        className="border-slate-200 dark:border-slate-800"
                    >
                        <CalendarClock className="w-4 h-4 mr-2" />
                        Zeitraum festschreiben
                    </Button>
                    <Link to={`/${tenant}/bookings/create`}>
                        <Button className="shadow-lg shadow-blue-600/20 hover:shadow-blue-600/30 transition-all duration-300 bg-gradient-to-r from-blue-600 to-indigo-600 hover:from-blue-700 hover:to-indigo-700">
                            <Plus className="w-4 h-4 mr-2" />
                            Neue Buchung
                        </Button>
                    </Link>
                </div>
            </div>

            {/* SPEC-05 (Teil B): GoBD-Frist-Banner - Entwürfe älter als der Vormonat */}
            {lockStatus?.gobd_deadline_exceeded && (
                <Alert variant="destructive" className="bg-amber-50 dark:bg-amber-950/30 border-amber-300 dark:border-amber-800 text-amber-900 dark:text-amber-200">
                    <ShieldAlert className="h-4 w-4 !text-amber-600 dark:!text-amber-400" />
                    <AlertTitle>GoBD-Frist beachten</AlertTitle>
                    <AlertDescription>
                        {lockStatus.open_drafts_count} Entwürfe sind älter als der Vormonat und noch nicht festgeschrieben
                        {lockStatus.oldest_open_draft_date && ` (ältester: ${formatDate(lockStatus.oldest_open_draft_date)})`}.
                        Bitte zeitnah über „Zeitraum festschreiben" abschließen.
                    </AlertDescription>
                </Alert>
            )}

            {/* Filters Row */}
            <div className="flex flex-col lg:flex-row gap-4 items-stretch lg:items-center bg-white dark:bg-slate-900/50 p-4 rounded-xl border border-slate-200 dark:border-slate-800 shadow-sm">
                <DateRangeSelector defaultPreset="lastMonth" onRangeChange={(from, to) => setDateRange({ from, to })} className="w-full lg:w-auto" />
                <div className="relative flex-1">
                    <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
                    <Input
                        placeholder="Suchen nach TEXT, ID, BETRAG..."
                        value={searchQuery}
                        onChange={(e) => setSearchQuery(e.target.value)}
                        className="pl-9 bg-white dark:bg-slate-950 border-slate-200 dark:border-slate-800"
                    />
                </div>
            </div>

            {/* Stats - Clickable Filter Cards */}
            <div className="grid grid-cols-2 md:grid-cols-3 gap-3 md:gap-6">
                <Card
                    className={`relative overflow-hidden border-none shadow-lg md:shadow-xl backdrop-blur-xl group hover:scale-[1.02] transition-all duration-300 cursor-pointer ${statusFilter === 'all'
                        ? 'bg-blue-50/90 dark:bg-blue-950/50 ring-2 ring-blue-500'
                        : 'bg-white/80 dark:bg-slate-950/80 hover:bg-blue-50/50 dark:hover:bg-blue-950/30'
                        }`}
                    onClick={() => setStatusFilter('all')}
                >
                    <div className="absolute inset-0 bg-gradient-to-br from-blue-500/10 to-transparent opacity-0 group-hover:opacity-100 transition-opacity" />
                    <CardContent className="p-4 md:p-6 flex items-center justify-between relative z-10">
                        <div>
                            <p className="text-xs md:text-sm font-medium text-slate-500 dark:text-slate-400">Gesamt</p>
                            <div className="text-2xl md:text-3xl font-bold text-slate-900 dark:text-slate-100 mt-1 md:mt-2">{filteredCount}</div>
                        </div>
                        <div className="h-10 w-10 md:h-12 md:w-12 rounded-xl bg-blue-100 dark:bg-blue-900/30 flex items-center justify-center shadow-inner">
                            <FileText className="w-5 h-5 md:w-6 md:h-6 text-blue-600 dark:text-blue-400" />
                        </div>
                    </CardContent>
                </Card>
                <Card
                    className={`relative overflow-hidden border-none shadow-lg md:shadow-xl backdrop-blur-xl group hover:scale-[1.02] transition-all duration-300 cursor-pointer ${statusFilter === 'draft'
                        ? 'bg-amber-50/90 dark:bg-amber-950/50 ring-2 ring-amber-500'
                        : 'bg-white/80 dark:bg-slate-900/80 hover:bg-amber-50/50 dark:hover:bg-amber-950/30'
                        }`}
                    onClick={() => setStatusFilter('draft')}
                >
                    <div className="absolute inset-0 bg-gradient-to-br from-amber-500/10 to-transparent opacity-0 group-hover:opacity-100 transition-opacity" />
                    <CardContent className="p-4 md:p-6 flex items-center justify-between relative z-10">
                        <div>
                            <p className="text-xs md:text-sm font-medium text-slate-500 dark:text-slate-400">Entwürfe</p>
                            <div className="text-2xl md:text-3xl font-bold text-amber-600 dark:text-amber-500 mt-1 md:mt-2">{draftCount}</div>
                        </div>
                        <div className="h-10 w-10 md:h-12 md:w-12 rounded-xl bg-amber-100 dark:bg-amber-900/30 flex items-center justify-center shadow-inner">
                            <AlertCircle className="w-5 h-5 md:w-6 md:h-6 text-amber-600 dark:text-amber-400" />
                        </div>
                    </CardContent>
                </Card>
                <Card
                    className={`relative overflow-hidden border-none shadow-lg md:shadow-xl backdrop-blur-xl group hover:scale-[1.02] transition-all duration-300 cursor-pointer ${statusFilter === 'posted'
                        ? 'bg-emerald-50/90 dark:bg-emerald-950/50 ring-2 ring-emerald-500'
                        : 'bg-white/80 dark:bg-slate-900/80 hover:bg-emerald-50/50 dark:hover:bg-emerald-950/30'
                        }`}
                    onClick={() => setStatusFilter('posted')}
                >
                    <div className="absolute inset-0 bg-gradient-to-br from-emerald-500/10 to-transparent opacity-0 group-hover:opacity-100 transition-opacity" />
                    <CardContent className="p-4 md:p-6 flex items-center justify-between relative z-10">
                        <div>
                            <p className="text-xs md:text-sm font-medium text-slate-500 dark:text-slate-400">Gebucht</p>
                            <div className="text-2xl md:text-3xl font-bold text-emerald-600 dark:text-emerald-500 mt-1 md:mt-2">{postedCount}</div>
                        </div>
                        <div className="h-10 w-10 md:h-12 md:w-12 rounded-xl bg-emerald-100 dark:bg-emerald-900/30 flex items-center justify-center shadow-inner">
                            <CheckCircle2 className="w-5 h-5 md:w-6 md:h-6 text-emerald-600 dark:text-emerald-400" />
                        </div>
                    </CardContent>
                </Card>
            </div>

            {/* Filters & Table */}
            <Card className="border-none shadow-xl bg-white/80 dark:bg-slate-950/80 backdrop-blur-xl overflow-hidden">
                <CardHeader className="border-b border-slate-100 dark:border-slate-800/50 p-4 md:p-6">
                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            variant={statusFilter === 'all' ? 'secondary' : 'ghost'}
                            onClick={() => setStatusFilter('all')}
                            size="sm"
                            className={`h-8 px-3 rounded-md transition-all ${statusFilter === 'all' ? 'shadow-sm bg-white dark:bg-slate-800' : ''}`}
                        >
                            Alle
                        </Button>
                        <Button
                            variant={statusFilter === 'draft' ? 'secondary' : 'ghost'}
                            onClick={() => setStatusFilter('draft')}
                            size="sm"
                            className={`h-8 px-3 rounded-md transition-all ${statusFilter === 'draft' ? 'shadow-sm bg-white dark:bg-slate-800 text-amber-600 dark:text-amber-400' : ''}`}
                        >
                            Entwürfe
                        </Button>
                        <Button
                            variant={statusFilter === 'posted' ? 'secondary' : 'ghost'}
                            onClick={() => setStatusFilter('posted')}
                            size="sm"
                            className={`h-8 px-3 rounded-md transition-all ${statusFilter === 'posted' ? 'shadow-sm bg-white dark:bg-slate-800 text-emerald-600 dark:text-emerald-400' : ''}`}
                        >
                            Gebucht
                        </Button>
                    </div>
                </CardHeader>
                <CardContent className="p-0">
                    {isLoading ? (
                        <div className="p-12 text-center">
                            <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-blue-600 mx-auto mb-4"></div>
                            <p className="text-slate-500 dark:text-slate-400">Lade Buchungen...</p>
                        </div>
                    ) : !bookingsList || bookingsList.length === 0 ? (
                        <div className="p-16 text-center">
                            <div className="w-16 h-16 bg-slate-100 dark:bg-slate-800 rounded-full flex items-center justify-center mx-auto mb-6">
                                <FileText className="w-8 h-8 text-slate-400" />
                            </div>
                            <h3 className="text-xl font-semibold text-slate-900 dark:text-slate-100 mb-2">Keine Buchungen gefunden</h3>
                            <p className="text-slate-500 dark:text-slate-400 mb-8 max-w-md mx-auto">
                                {statusFilter !== 'all'
                                    ? `Es wurden keine Buchungen mit dem Status "${statusFilter === 'draft' ? 'Entwurf' : 'Gebucht'}" gefunden.`
                                    : 'Beginnen Sie mit Ihrer ersten Buchung, um Ihre Finanzen zu verwalten.'}
                            </p>
                            <Link to={`/${tenant}/bookings/create`}>
                                <Button size="lg" className="shadow-lg shadow-blue-500/20">
                                    <Plus className="w-5 h-5 mr-2" />
                                    Erste Buchung erstellen
                                </Button>
                            </Link>
                        </div>
                    ) : (
                        <div className="overflow-x-auto">
                            {/* Mobile List View */}
                            <div className="md:hidden divide-y divide-slate-100 dark:divide-slate-800">
                                {bookingsList.map((booking) => (
                                    <div
                                        key={booking.id}
                                        className="p-4 active:bg-slate-50 dark:active:bg-slate-800/50 transition-colors cursor-pointer group"
                                        onClick={() => viewDetails(booking.id)}
                                    >
                                        <div className="flex justify-between items-start mb-1">
                                            <span className="font-mono font-bold text-slate-900 dark:text-slate-100">
                                                #{booking.id}
                                            </span>
                                            <span className="font-bold text-slate-900 dark:text-slate-100">
                                                {formatCurrency(calculateAmount(booking.lines))}
                                            </span>
                                        </div>

                                        <div className="flex justify-between items-end mb-2">
                                            <div className="font-medium text-slate-900 dark:text-slate-100 line-clamp-2 pr-4">
                                                {booking.description}
                                            </div>
                                            <Badge variant={statusVariants[booking.status]} className="text-[10px] h-5 px-1.5 shadow-none shrink-0">
                                                {statusLabels[booking.status]}
                                            </Badge>
                                        </div>

                                        <div className="flex items-center justify-between mt-2 text-xs text-slate-500 dark:text-slate-400">
                                            <div className="flex items-center gap-2">
                                                <Calendar className="w-3.5 h-3.5" />
                                                {formatDate(booking.booking_date)}
                                            </div>
                                            <div className="flex items-center gap-1">
                                                <div className="w-1.5 h-1.5 rounded-full bg-slate-300 dark:bg-slate-600" />
                                                {booking.lines?.length || 0} Pos.
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>

                            {/* Desktop Table View */}
                            <Table className="hidden md:table w-full">
                                <TableHeader className="bg-slate-50/80 dark:bg-slate-900/50 backdrop-blur-sm">
                                    <TableRow className="hover:bg-transparent border-slate-100 dark:border-slate-800">
                                        <TableHead className="w-[80px] font-semibold text-slate-600 dark:text-slate-300">ID</TableHead>
                                        <TableHead className="font-semibold text-slate-600 dark:text-slate-300">Datum</TableHead>
                                        <TableHead className="font-semibold text-slate-600 dark:text-slate-300">Beschreibung</TableHead>
                                        <TableHead scope="col" className="text-right font-semibold text-slate-600 dark:text-slate-300">Betrag</TableHead>
                                        <TableHead className="font-semibold text-slate-600 dark:text-slate-300">Status</TableHead>
                                        <TableHead className="font-semibold text-slate-600 dark:text-slate-300">Zeilen</TableHead>
                                        <TableHead className="text-right font-semibold text-slate-600 dark:text-slate-300">Aktionen</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {bookingsList.map((booking) => {
                                        const canReverse = booking.status === 'posted' && booking.locked_at;
                                        const canLock = booking.status === 'draft';
                                        const accountCodes = { debit: new Set<string>(), credit: new Set<string>() };
                                        for (const line of booking.lines ?? []) {
                                            if (line.account?.code) {
                                                accountCodes[line.type].add(line.account.code);
                                            }
                                        }

                                        return (
                                            <TableRow
                                                key={booking.id}
                                                className="hover:bg-blue-50/50 dark:hover:bg-blue-900/10 transition-colors border-slate-100 dark:border-slate-800 group cursor-pointer"
                                                onClick={() => viewDetails(booking.id)}
                                            >
                                                <TableCell className="font-mono font-medium text-slate-500 dark:text-slate-400 group-hover:text-blue-600 dark:group-hover:text-blue-400 transition-colors">
                                                    #{booking.id}
                                                </TableCell>
                                                <TableCell className="text-slate-700 dark:text-slate-300">
                                                    <div className="flex items-center gap-2">
                                                        <Calendar className="w-4 h-4 text-slate-400" />
                                                        {formatDate(booking.booking_date)}
                                                    </div>
                                                </TableCell>
                                                <TableCell className="text-slate-900 dark:text-slate-100 font-medium">
                                                    {booking.description}
                                                    {(accountCodes.debit.size > 0 || accountCodes.credit.size > 0) && (
                                                        <div className="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs font-normal text-slate-600 dark:text-slate-400">
                                                            {accountCodes.debit.size > 0 && <span>Soll {Array.from(accountCodes.debit).join(', ')}</span>}
                                                            {accountCodes.credit.size > 0 && <span>Haben {Array.from(accountCodes.credit).join(', ')}</span>}
                                                        </div>
                                                    )}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap text-right font-semibold tabular-nums text-slate-900 dark:text-slate-100">
                                                    {booking.lines?.length ? formatCurrency(calculateAmount(booking.lines)) : '—'}
                                                </TableCell>
                                                <TableCell>
                                                    <Badge variant={statusVariants[booking.status]} className="shadow-sm">
                                                        {statusLabels[booking.status]}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell className="text-slate-500 dark:text-slate-400">
                                                    <div className="flex items-center gap-1">
                                                        <span className="font-mono">{booking.lines?.length || 0}</span>
                                                        <span className="text-xs text-slate-400">Pos.</span>
                                                    </div>
                                                </TableCell>
                                                <TableCell className="text-right" onClick={(e) => e.stopPropagation()}>
                                                    <div className="flex items-center justify-end gap-2 opacity-0 group-hover:opacity-100 transition-opacity duration-200">
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            onClick={() => viewDetails(booking.id)}
                                                            className="h-8 px-2 text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300 hover:bg-blue-50 dark:hover:bg-blue-900/20"
                                                        >
                                                            <Eye className="w-4 h-4 mr-1" />
                                                            Details
                                                        </Button>
                                                        {canLock && (
                                                            <Button
                                                                variant="ghost"
                                                                size="sm"
                                                                onClick={() => handleLock(booking.id)}
                                                                className="h-8 px-2 text-emerald-600 hover:text-emerald-700 dark:text-emerald-400 dark:hover:text-emerald-300 hover:bg-emerald-50 dark:hover:bg-emerald-900/20"
                                                                disabled={lockMutation.isPending}
                                                            >
                                                                <Lock className="w-4 h-4 mr-1" />
                                                                Buchen
                                                            </Button>
                                                        )}
                                                        {canDiscardDraft && canLock && !booking.beleg && (
                                                            <Button variant="ghost" size="sm" disabled={discardMutation.isPending}
                                                                onClick={() => handleDiscard(booking)}>
                                                                Entwurf verwerfen
                                                            </Button>
                                                        )}
                                                        {canReverse && (
                                                            <Button
                                                                variant="ghost"
                                                                size="sm"
                                                                onClick={() => handleReverse(booking)}
                                                                className="h-8 px-2 text-rose-600 hover:text-rose-700 dark:text-rose-400 dark:hover:text-rose-300 hover:bg-rose-50 dark:hover:bg-rose-900/20"
                                                                disabled={reverseMutation.isPending}
                                                            >
                                                                <RotateCcw className="w-4 h-4 mr-1" />
                                                                Stornieren
                                                            </Button>
                                                        )}
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </CardContent>
            </Card>

            {/* Details Dialog */}
            <Dialog open={!!selectedBooking} onOpenChange={(open) => !open && setSelectedBooking(null)}>
                <DialogContent className="max-w-4xl max-h-[90vh] overflow-y-auto bg-white/95 dark:bg-slate-900/95 backdrop-blur-xl border-slate-200 dark:border-slate-800 shadow-2xl">
                    <DialogHeader>
                        <DialogTitle className="text-2xl flex items-center gap-3">
                            <div className="h-10 w-10 rounded-lg bg-blue-100 dark:bg-blue-900/30 flex items-center justify-center">
                                <FileText className="w-6 h-6 text-blue-600 dark:text-blue-400" />
                            </div>
                            <div>
                                <span>Buchungsdetails</span>
                                <p className="text-sm font-normal text-slate-500 dark:text-slate-400 mt-1">
                                    Detaillierte Ansicht der Buchung #{selectedBooking?.id}
                                </p>
                            </div>
                        </DialogTitle>
                    </DialogHeader>

                    {selectedBooking && (
                        <div className="space-y-8 mt-6">
                            {/* Header Info */}
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-6 p-6 bg-slate-50/80 dark:bg-slate-900/50 rounded-xl border border-slate-100 dark:border-slate-800">
                                <div>
                                    <p className="text-sm font-medium text-slate-500 dark:text-slate-400 mb-1">Buchungs-ID</p>
                                    <p className="text-lg font-bold text-slate-900 dark:text-slate-100 font-mono">#{selectedBooking.id}</p>
                                </div>
                                <div>
                                    <p className="text-sm font-medium text-slate-500 dark:text-slate-400 mb-1">Datum</p>
                                    <p className="text-lg font-semibold text-slate-900 dark:text-slate-100 flex items-center gap-2">
                                        <Calendar className="w-5 h-5 text-slate-400" />
                                        {formatDate(selectedBooking.booking_date)}
                                    </p>
                                </div>
                                <div className="md:col-span-2">
                                    <p className="text-sm font-medium text-slate-500 dark:text-slate-400 mb-1">Beschreibung</p>
                                    <p className="text-lg font-semibold text-slate-900 dark:text-slate-100">{selectedBooking.description}</p>
                                </div>
                                <div>
                                    <p className="text-sm font-medium text-slate-500 dark:text-slate-400 mb-2">Status</p>
                                    <Badge variant={statusVariants[selectedBooking.status]} className="text-sm px-3 py-1">
                                        {statusLabels[selectedBooking.status]}
                                    </Badge>
                                </div>
                                {selectedBooking.locked_at && (
                                    <div>
                                        <p className="text-sm font-medium text-slate-500 dark:text-slate-400 mb-1">Gebucht am</p>
                                        <p className="text-sm font-medium text-slate-900 dark:text-slate-100 flex items-center gap-2 bg-emerald-50 dark:bg-emerald-900/20 text-emerald-700 dark:text-emerald-400 px-3 py-1 rounded-full w-fit">
                                            <Lock className="w-3 h-3" />
                                            {formatDate(selectedBooking.locked_at)}
                                        </p>
                                    </div>
                                )}
                            </div>

                            {/* Beleg Info */}
                            {selectedBooking.beleg && (
                                <div className="bg-blue-50/50 dark:bg-blue-900/10 rounded-xl border border-blue-100 dark:border-blue-800 p-4">
                                    <h4 className="text-sm font-medium text-blue-900 dark:text-blue-100 mb-3 flex items-center gap-2">
                                        <Paperclip className="w-4 h-4" />
                                        Verknüpfter Beleg
                                    </h4>
                                    <div className="flex items-center justify-between bg-white dark:bg-slate-900 p-3 rounded-lg border border-blue-100 dark:border-blue-800">
                                        <div className="flex items-center gap-3">
                                            <div className="h-10 w-10 bg-blue-100 dark:bg-blue-900/30 rounded-lg flex items-center justify-center">
                                                <FileText className="w-5 h-5 text-blue-600 dark:text-blue-400" />
                                            </div>
                                            <div>
                                                <p className="font-medium text-slate-900 dark:text-slate-100">
                                                    {selectedBooking.beleg.document_number}
                                                </p>
                                                <p className="text-sm text-slate-500 dark:text-slate-400">
                                                    {selectedBooking.beleg.title}
                                                </p>
                                            </div>
                                        </div>
                                        {selectedBooking.beleg.file_path && (
                                            <a
                                                href={`/api/belege/${selectedBooking.beleg.id}/download`}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                            >
                                                <Button variant="outline" size="sm" className="gap-2 hover:bg-blue-50 dark:hover:bg-blue-900/20 text-blue-600 dark:text-blue-400 border-blue-200 dark:border-blue-800">
                                                    <Download className="w-4 h-4" />
                                                    Öffnen
                                                </Button>
                                            </a>
                                        )}
                                    </div>
                                </div>
                            )}

                            {/* Booking Lines */}
                            <div>
                                <h3 className="text-lg font-bold text-slate-900 dark:text-slate-100 mb-4 flex items-center gap-2">
                                    <div className="h-8 w-1 bg-blue-500 rounded-full"></div>
                                    Buchungszeilen
                                </h3>
                                <div className="border border-slate-200 dark:border-slate-700 rounded-xl overflow-hidden shadow-sm">
                                    <Table>
                                        <TableHeader className="bg-slate-50 dark:bg-slate-800/80">
                                            <TableRow>
                                                <TableHead className="font-semibold">Konto</TableHead>
                                                <TableHead className="font-semibold">Typ</TableHead>
                                                <TableHead className="text-right font-semibold">Betrag</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {selectedBooking.lines?.map((line) => (
                                                <TableRow key={line.id} className="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                                                    <TableCell className="text-sm text-slate-900 dark:text-slate-100 font-medium">
                                                        {line.account ? (
                                                            <div className="flex flex-col">
                                                                <span className="font-mono text-xs text-slate-500">{line.account.code}</span>
                                                                <span>{line.account.name}</span>
                                                            </div>
                                                        ) : 'N/A'}
                                                    </TableCell>
                                                    <TableCell>
                                                        <Badge variant={line.type === 'debit' ? 'default' : 'secondary'} className={line.type === 'debit' ? 'bg-blue-100 text-blue-700 hover:bg-blue-200 dark:bg-blue-900/30 dark:text-blue-400 border-blue-200 dark:border-blue-800' : 'bg-emerald-100 text-emerald-700 hover:bg-emerald-200 dark:bg-emerald-900/30 dark:text-emerald-400 border-emerald-200 dark:border-emerald-800'}>
                                                            {line.type === 'debit' ? 'Soll' : 'Haben'}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell className="text-right font-mono font-bold text-slate-900 dark:text-slate-100">
                                                        {formatCurrency(line.amount)}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            </div>

                            {/* SPEC-08: Kostenzuordnung (Projekt / Kostenstelle) - auch nachträglich änderbar */}
                            {(settings?.module_projects_enabled || settings?.module_cost_centers_enabled) && (
                                <div>
                                    <h3 className="text-lg font-bold text-slate-900 dark:text-slate-100 mb-4 flex items-center gap-2">
                                        <div className="h-8 w-1 bg-blue-500 rounded-full"></div>
                                        Kostenzuordnung
                                    </h3>
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                        {settings?.module_projects_enabled && (
                                            <div>
                                                <label className="text-sm font-medium text-slate-700 dark:text-slate-300 block mb-2">Projekt</label>
                                                <ProjectSelector value={dimProject} onChange={setDimProject} />
                                            </div>
                                        )}
                                        {settings?.module_cost_centers_enabled && (
                                            <div>
                                                <label className="text-sm font-medium text-slate-700 dark:text-slate-300 block mb-2">Kostenstelle</label>
                                                <CostCenterSelector value={dimCostCenter} onChange={setDimCostCenter} />
                                            </div>
                                        )}
                                    </div>
                                    <div className="mt-3 flex items-center gap-2">
                                        <Button size="sm" onClick={() => updateDimsMutation.mutate()} disabled={updateDimsMutation.isPending}>
                                            {updateDimsMutation.isPending ? 'Speichere…' : 'Zuordnung speichern'}
                                        </Button>
                                        {dimSaved ? (
                                            <span className="inline-flex items-center gap-1 text-sm font-medium text-emerald-600 dark:text-emerald-400">
                                                <CheckCircle2 className="w-4 h-4" /> Zuordnung gespeichert
                                            </span>
                                        ) : (
                                            <span className="text-xs text-muted-foreground">Auch bei festgeschriebenen Buchungen möglich (reine Auswertungs-Dimension).</span>
                                        )}
                                    </div>
                                </div>
                            )}

                            {/* Actions */}
                            <div className="flex justify-end gap-3 pt-6 border-t border-slate-200 dark:border-slate-700">
                                {selectedBooking.status === 'draft' && (
                                    <Button
                                        onClick={() => {
                                            handleLock(selectedBooking.id);
                                            setSelectedBooking(null);
                                        }}
                                        className="bg-emerald-600 hover:bg-emerald-700 text-white shadow-lg shadow-emerald-500/20"
                                    >
                                        <Lock className="w-4 h-4 mr-2" />
                                        Jetzt buchen
                                    </Button>
                                )}
                                {canDiscardDraft && selectedBooking.status === 'draft' && !selectedBooking.beleg && (
                                    <Button variant="outline" disabled={discardMutation.isPending}
                                        onClick={() => handleDiscard(selectedBooking)}>
                                        Entwurf verwerfen
                                    </Button>
                                )}
                                {selectedBooking.status === 'posted' && selectedBooking.locked_at && (
                                    <Button
                                        onClick={() => handleReverse(selectedBooking)}
                                        variant="destructive"
                                        className="shadow-lg shadow-red-500/20"
                                        disabled={reverseMutation.isPending}
                                    >
                                        <RotateCcw className="w-4 h-4 mr-2" />
                                        Stornieren
                                    </Button>
                                )}
                                <Button variant="outline" onClick={() => setSelectedBooking(null)}>
                                    Schließen
                                </Button>
                            </div>
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            {/* SPEC-05 (Teil B): Periodenfestschreibung (Monatsabschluss) */}
            <Dialog open={showLockPeriodDialog} onOpenChange={setShowLockPeriodDialog}>
                <DialogContent className="max-w-md bg-white dark:bg-slate-900 border-slate-200 dark:border-slate-800">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <CalendarClock className="w-5 h-5 text-blue-600 dark:text-blue-400" />
                            Zeitraum festschreiben
                        </DialogTitle>
                        <DialogDescription>
                            Alle Entwürfe mit Buchungsdatum bis einschließlich des gewählten Datums werden GoBD-konform
                            festgeschrieben und erhalten eine lückenlose Journalnummer.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-4 py-2">
                        <div>
                            <Label htmlFor="lock-until-date">Festschreiben bis (einschließlich)</Label>
                            <Input
                                id="lock-until-date"
                                type="date"
                                value={lockUntilDate}
                                onChange={(e) => setLockUntilDate(e.target.value)}
                                className="mt-1.5 bg-white dark:bg-slate-950"
                            />
                        </div>

                        <div className="rounded-lg border border-blue-200 dark:border-blue-800 bg-blue-50 dark:bg-blue-950/30 p-3 text-sm text-blue-900 dark:text-blue-200">
                            <strong>{affectedDraftsCount}</strong> {affectedDraftsCount === 1 ? 'Entwurf' : 'Entwürfe'} werden festgeschrieben.
                            {lockStatus?.books_locked_until && (
                                <div className="mt-1 text-xs text-blue-700 dark:text-blue-400">
                                    Aktuell festgeschrieben bis: {formatDate(lockStatus.books_locked_until)}
                                </div>
                            )}
                        </div>

                        <Alert variant="destructive" className="bg-rose-50 dark:bg-rose-950/30 border-rose-300 dark:border-rose-800 text-rose-900 dark:text-rose-200">
                            <ShieldAlert className="h-4 w-4 !text-rose-600 dark:!text-rose-400" />
                            <AlertTitle>Unwiderruflich</AlertTitle>
                            <AlertDescription>
                                Diese Aktion kann nicht rückgängig gemacht werden. Eine Korrektur festgeschriebener
                                Buchungen ist danach nur noch per Storno (Gegenbuchung) möglich.
                            </AlertDescription>
                        </Alert>
                    </div>

                    <DialogFooter>
                        <Button variant="outline" onClick={() => setShowLockPeriodDialog(false)}>
                            Abbrechen
                        </Button>
                        <Button
                            onClick={async () => {
                                if (await confirmAction(`⚠️ Zeitraum bis ${formatDate(lockUntilDate)} unwiderruflich festschreiben?\n\n${affectedDraftsCount} Entwurf/Entwürfe werden festgeschrieben.`, { label: 'Festschreiben' })) {
                                    lockPeriodMutation.mutate(lockUntilDate);
                                }
                            }}
                            disabled={lockPeriodMutation.isPending || !lockUntilDate}
                            className="bg-blue-600 hover:bg-blue-700 text-white"
                        >
                            <Lock className="w-4 h-4 mr-2" />
                            {lockPeriodMutation.isPending ? 'Wird festgeschrieben...' : 'Festschreiben'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
