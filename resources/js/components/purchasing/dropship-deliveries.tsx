import { Link } from '@inertiajs/react';
import StatusBadge from '@/components/status-badge';
import { formatDate } from '@/pages/purchasing/format';
import { show as documentShow } from '@/routes/inventory/documents';
import { photo } from '@/routes/purchasing/dropship';
import type { DropshipConfirmationRow } from '@/types/dropship';

/** Drop-ship deliveries confirmed on a purchase order (DS documents, supplier DR, proof, billing). */
export default function DropshipDeliveries({
    confirmations,
    viewPrices,
}: {
    confirmations: DropshipConfirmationRow[];
    viewPrices: boolean;
}) {
    return (
        <section
            aria-labelledby="po-dropship-deliveries"
            className="grid gap-2 rounded-lg border border-border p-4"
        >
            <h2
                id="po-dropship-deliveries"
                className="text-[15px] font-semibold"
            >
                Deliveries to the customer
            </h2>
            <ul className="grid gap-1.5 text-sm">
                {confirmations.map((row) => (
                    <li
                        key={row.id}
                        className="flex flex-wrap items-center gap-2"
                    >
                        {row.document ? (
                            <Link
                                href={documentShow(row.document.id).url}
                                className="font-medium tabular-nums hover:underline"
                            >
                                {row.document.number}
                            </Link>
                        ) : (
                            <span className="font-medium">Delivery</span>
                        )}
                        <span className="text-muted-foreground">
                            {formatDate(row.delivered_on)}
                        </span>
                        {row.document?.reversed ? (
                            <StatusBadge tone="muted">Reversed</StatusBadge>
                        ) : row.billed ? (
                            <StatusBadge tone="success">
                                Billed {row.billed.reference ?? ''}
                            </StatusBadge>
                        ) : (
                            <StatusBadge tone="info">
                                Not yet billed
                            </StatusBadge>
                        )}
                        <span>
                            {row.items
                                .map(
                                    (item) =>
                                        item.item +
                                        ' × ' +
                                        item.qty +
                                        ' ' +
                                        item.unit +
                                        (item.lot_no
                                            ? ' (lot ' + item.lot_no + ')'
                                            : ''),
                                )
                                .join('; ')}
                        </span>
                        <span className="text-muted-foreground">
                            · DR {row.supplier_dr_no} · received by{' '}
                            {row.received_by_name}
                            {row.confirmed_by
                                ? ' · confirmed by ' + row.confirmed_by
                                : ''}
                        </span>
                        {viewPrices && row.amount && (
                            <span className="tabular-nums">
                                · ₱{row.amount}
                            </span>
                        )}
                        {row.has_photo && (
                            <a
                                href={photo(row.id).url}
                                target="_blank"
                                rel="noreferrer"
                                className="underline"
                            >
                                Proof of delivery
                            </a>
                        )}
                    </li>
                ))}
            </ul>
        </section>
    );
}
