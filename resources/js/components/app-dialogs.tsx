import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

type ConfirmationOptions = {
    label: string;
    destructive?: boolean;
};

type DialogRequest = {
    message: string;
    previousFocus: Element | null;
} & (
    | { kind: 'notice' }
    | { kind: 'confirmation'; options: ConfirmationOptions; resolve: (accepted: boolean) => void }
);

type AppDialogs = {
    showNotice: (message: string) => void;
    confirmAction: (message: string, options: ConfirmationOptions) => Promise<boolean>;
};

const AppDialogsContext = createContext<AppDialogs | null>(null);

export function AppDialogsProvider({ children }: { children: ReactNode }) {
    const [requests, setRequests] = useState<DialogRequest[]>([]);
    const current = requests[0];
    const cancelButton = useRef<HTMLButtonElement>(null);
    const actionButton = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        if (current) (cancelButton.current ?? actionButton.current)?.focus();
    }, [current]);

    const showNotice = useCallback((message: string) => {
        const request: DialogRequest = { kind: 'notice', message: String(message), previousFocus: document.activeElement };
        setRequests((pending) => [...pending, request]);
    }, []);

    const confirmAction = useCallback((message: string, options: ConfirmationOptions) => {
        return new Promise<boolean>((resolve) => {
            const request: DialogRequest = { kind: 'confirmation', message, options, resolve, previousFocus: document.activeElement };
            setRequests((pending) => [...pending, request]);
        });
    }, []);

    const dialogs = useMemo(() => ({ showNotice, confirmAction }), [showNotice, confirmAction]);

    const close = (accepted: boolean) => {
        if (!current) return;

        setRequests((pending) => pending.filter((request) => request !== current));
        if (current.kind === 'confirmation') current.resolve(accepted);
    };

    return (
        <AppDialogsContext.Provider value={dialogs}>
            {children}
            <Dialog open={!!current} onOpenChange={(open) => { if (!open) close(false); }}>
                {current && (
                    <DialogContent
                        role={current.kind === 'confirmation' ? 'alertdialog' : 'dialog'}
                        className="max-h-[90vh] w-[calc(100%_-_2rem)] max-w-md overflow-y-auto rounded-lg"
                        onInteractOutside={(event) => event.preventDefault()}
                        onCloseAutoFocus={(event) => {
                            const previousFocus = current.previousFocus;
                            if (previousFocus instanceof HTMLElement && previousFocus.isConnected) {
                                event.preventDefault();
                                previousFocus.focus();
                            }
                        }}
                    >
                        <DialogHeader>
                            <DialogTitle>{current.kind === 'confirmation' ? 'Aktion bestätigen' : 'Hinweis'}</DialogTitle>
                            <DialogDescription className="whitespace-pre-line break-words">{current.message}</DialogDescription>
                        </DialogHeader>
                        <DialogFooter>
                            {current.kind === 'confirmation' && (
                                <Button ref={cancelButton} type="button" variant="outline" onClick={() => close(false)}>Abbrechen</Button>
                            )}
                            <Button
                                ref={actionButton}
                                type="button"
                                variant={current.kind === 'confirmation' && current.options.destructive ? 'destructive' : 'default'}
                                onClick={() => close(true)}
                            >
                                {current.kind === 'confirmation' ? current.options.label : 'OK'}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                )}
            </Dialog>
        </AppDialogsContext.Provider>
    );
}

export function useAppDialogs() {
    const dialogs = useContext(AppDialogsContext);
    if (!dialogs) throw new Error('useAppDialogs requires AppDialogsProvider');

    return dialogs;
}
