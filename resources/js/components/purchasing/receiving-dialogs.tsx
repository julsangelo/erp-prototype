import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import {
    FieldError,
    fieldStyle,
    SelectBox,
} from '@/components/inventory/shared';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { close } from '@/routes/purchasing/orders';
import { store as storeAcceptance } from '@/routes/purchasing/orders/acceptances';
import { store as storeDelivery } from '@/routes/purchasing/orders/deliveries';
import type { PurchaseOrderReceiving } from '@/types/purchase-orders';

const textareaStyle =
    'rounded-md border border-input bg-transparent px-3 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive dark:bg-muted/50';

function today(): string {
    const now = new Date();
    const pad = (value: number) => String(value).padStart(2, '0');

    return (
        now.getFullYear() +
        '-' +
        pad(now.getMonth() + 1) +
        '-' +
        pad(now.getDate())
    );
}

function Dialog({
    trigger,
    title,
    description,
    open,
    onOpenChange,
    busy,
    submitLabel,
    destructive,
    onSubmit,
    children,
}: {
    trigger: ReactNode;
    title: string;
    description: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    busy: boolean;
    submitLabel: string;
    destructive?: boolean;
    onSubmit: () => void;
    children: ReactNode;
}) {
    return (
        <AlertDialog
            open={open}
            onOpenChange={(next) => {
                if (!busy) {
                    onOpenChange(next);
                }
            }}
        >
            <AlertDialogTrigger asChild>{trigger}</AlertDialogTrigger>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>{title}</AlertDialogTitle>
                    <AlertDialogDescription>
                        {description}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <div className="grid gap-3">{children}</div>
                <AlertDialogFooter>
                    <AlertDialogCancel disabled={busy}>
                        Cancel
                    </AlertDialogCancel>
                    <Button
                        variant={destructive ? 'destructive' : 'default'}
                        disabled={busy}
                        onClick={onSubmit}
                    >
                        {submitLabel}
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}

export function CloseOrderButton({ orderId }: { orderId: number }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: '' });

    return (
        <Dialog
            trigger={
                <Button variant="outline" size="sm">
                    Close PO
                </Button>
            }
            title="Close this purchase order?"
            description="The remaining qty is no longer expected: nothing more can be received and planning stops counting it."
            open={open}
            onOpenChange={setOpen}
            busy={form.processing}
            submitLabel="Close order"
            destructive
            onSubmit={() =>
                form.submit(close(orderId), {
                    preserveScroll: true,
                    onSuccess: () => setOpen(false),
                })
            }
        >
            <div className="grid gap-1.5">
                <Label htmlFor="close-reason">Reason</Label>
                <textarea
                    id="close-reason"
                    value={form.data.reason}
                    onChange={(event) =>
                        form.setData('reason', event.target.value)
                    }
                    maxLength={500}
                    rows={3}
                    aria-invalid={form.errors.reason ? true : undefined}
                    className={textareaStyle}
                />
                <FieldError message={form.errors.reason} />
            </div>
        </Dialog>
    );
}

export function ConfirmDeliveryButton({
    orderId,
    lines,
}: {
    orderId: number;
    lines: PurchaseOrderReceiving['delivery_lines'];
}) {
    const [open, setOpen] = useState(false);
    const first = lines[0];
    const form = useForm({
        purchase_order_line_id: first ? String(first.id) : '',
        qty: first?.open ?? '',
        received_at: today(),
        note: '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const selected = lines.find(
        (line) => String(line.id) === form.data.purchase_order_line_id,
    );

    return (
        <Dialog
            trigger={
                <Button size="sm" variant="outline">
                    Confirm delivery
                </Button>
            }
            title="Confirm delivery"
            description="For non-stock and asset lines: no stock moves. Non-stock goes Dr expense, asset Dr asset clearing; both Cr GRNI at the order price."
            open={open}
            onOpenChange={setOpen}
            busy={form.processing}
            submitLabel="Confirm delivery"
            onSubmit={() =>
                form.submit(storeDelivery(orderId), {
                    preserveScroll: true,
                    onSuccess: () => {
                        setOpen(false);
                        form.reset();
                    },
                })
            }
        >
            <div className="grid gap-1.5">
                <Label htmlFor="delivery-line">Line</Label>
                <SelectBox
                    id="delivery-line"
                    value={form.data.purchase_order_line_id}
                    onChange={(value) => {
                        const line = lines.find(
                            (option) => String(option.id) === value,
                        );
                        form.setData((data) => ({
                            ...data,
                            purchase_order_line_id: value,
                            qty: line?.open ?? data.qty,
                        }));
                    }}
                    invalid={Boolean(errors.purchase_order_line_id)}
                    options={lines.map((line) => ({
                        value: String(line.id),
                        label: line.label,
                    }))}
                />
                <FieldError message={errors.purchase_order_line_id} />
            </div>
            <div className="grid grid-cols-2 gap-3">
                <div className="grid gap-1.5">
                    <Label htmlFor="delivery-qty">
                        Qty{selected?.unit ? ' (' + selected.unit + ')' : ''}
                    </Label>
                    <Input
                        id="delivery-qty"
                        inputMode="decimal"
                        className={fieldStyle}
                        value={form.data.qty}
                        aria-invalid={Boolean(errors.qty)}
                        onChange={(event) =>
                            form.setData('qty', event.target.value)
                        }
                    />
                    <FieldError message={errors.qty} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="delivery-date">Delivered on</Label>
                    <Input
                        id="delivery-date"
                        type="date"
                        max={today()}
                        className={fieldStyle}
                        value={form.data.received_at}
                        aria-invalid={Boolean(errors.received_at)}
                        onChange={(event) =>
                            form.setData('received_at', event.target.value)
                        }
                    />
                    <FieldError message={errors.received_at} />
                </div>
            </div>
            <div className="grid gap-1.5">
                <Label htmlFor="delivery-note">Note</Label>
                <Input
                    id="delivery-note"
                    maxLength={500}
                    className={fieldStyle}
                    value={form.data.note}
                    onChange={(event) =>
                        form.setData('note', event.target.value)
                    }
                />
                <FieldError message={errors.note ?? errors.document} />
            </div>
        </Dialog>
    );
}

export function AcceptServiceButton({
    orderId,
    lines,
}: {
    orderId: number;
    lines: PurchaseOrderReceiving['service_lines'];
}) {
    const [open, setOpen] = useState(false);
    const first = lines[0];
    const form = useForm({
        purchase_order_line_id: first ? String(first.id) : '',
        pct: '100',
        accepted_at: today(),
        note: '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const selected = lines.find(
        (line) => String(line.id) === form.data.purchase_order_line_id,
    );

    return (
        <Dialog
            trigger={
                <Button size="sm" variant="outline">
                    Accept service
                </Button>
            }
            title="Accept service"
            description="Record how much of the service is done in total. The accepted share counts as received: Dr expense / Cr GRNI."
            open={open}
            onOpenChange={setOpen}
            busy={form.processing}
            submitLabel="Accept"
            onSubmit={() =>
                form.submit(storeAcceptance(orderId), {
                    preserveScroll: true,
                    onSuccess: () => {
                        setOpen(false);
                        form.reset();
                    },
                })
            }
        >
            <div className="grid gap-1.5">
                <Label htmlFor="acceptance-line">Service</Label>
                <SelectBox
                    id="acceptance-line"
                    value={form.data.purchase_order_line_id}
                    onChange={(value) =>
                        form.setData('purchase_order_line_id', value)
                    }
                    invalid={Boolean(errors.purchase_order_line_id)}
                    options={lines.map((line) => ({
                        value: String(line.id),
                        label: line.label,
                    }))}
                />
                <FieldError message={errors.purchase_order_line_id} />
            </div>
            <div className="grid grid-cols-2 gap-3">
                <div className="grid gap-1.5">
                    <Label htmlFor="acceptance-pct">% done in total</Label>
                    <Input
                        id="acceptance-pct"
                        inputMode="decimal"
                        className={fieldStyle}
                        value={form.data.pct}
                        aria-invalid={Boolean(errors.pct)}
                        aria-describedby="acceptance-pct-hint"
                        onChange={(event) =>
                            form.setData('pct', event.target.value)
                        }
                    />
                    <p
                        id="acceptance-pct-hint"
                        className="text-xs text-muted-foreground"
                    >
                        Accepted so far: {selected?.accepted_pct ?? '0'}%
                    </p>
                    <FieldError message={errors.pct} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="acceptance-date">Accepted on</Label>
                    <Input
                        id="acceptance-date"
                        type="date"
                        max={today()}
                        className={fieldStyle}
                        value={form.data.accepted_at}
                        aria-invalid={Boolean(errors.accepted_at)}
                        onChange={(event) =>
                            form.setData('accepted_at', event.target.value)
                        }
                    />
                    <FieldError message={errors.accepted_at} />
                </div>
            </div>
            <div className="grid gap-1.5">
                <Label htmlFor="acceptance-note">Note</Label>
                <Input
                    id="acceptance-note"
                    maxLength={500}
                    className={fieldStyle}
                    value={form.data.note}
                    onChange={(event) =>
                        form.setData('note', event.target.value)
                    }
                />
                <FieldError message={errors.note ?? errors.document} />
            </div>
        </Dialog>
    );
}
