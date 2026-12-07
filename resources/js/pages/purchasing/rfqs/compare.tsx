import { Link, router } from '@inertiajs/react';
import { ConfirmButton, PageHeader } from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { quoteTones, rfqTones } from '@/lib/sourcing';
import { award, index, show } from '@/routes/purchasing/rfqs';
import type { CompareProps } from '@/types/sourcing';
import { formatDate } from '../format';

export default function RfqCompare({ rfq, lines, quotes, can }: CompareProps) {
    const days = (value: number | null) =>
        value === null ? '—' : value + (value === 1 ? ' day' : ' days');

    return (
        <AppLayout
            title={'Compare ' + rfq.number}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'RFQs', href: index().url },
                { label: rfq.number, href: show(rfq.id).url },
                { label: 'Compare' },
            ]}
        >
            <PageHeader
                title={'Quotation comparison · ' + rfq.number}
                subtitle={
                    <span className="inline-flex flex-wrap items-center gap-2">
                        <StatusBadge tone={rfqTones[rfq.status]}>
                            {rfq.status_label}
                        </StatusBadge>
                        {quotes.length} of {rfq.invited} replied. Prices are in
                        pesos (unit price × rate); the lowest price per item and
                        the shortest lead time are marked.
                    </span>
                }
                actions={
                    <Button asChild variant="outline" size="sm">
                        <Link href={show(rfq.id).url}>Back to RFQ</Link>
                    </Button>
                }
            />

            {!can.view_prices && (
                <p className="rounded-md border border-border px-4 py-3 text-sm text-muted-foreground">
                    Prices are hidden because you do not have access to purchase
                    prices.
                </p>
            )}

            <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Item</TableHead>
                            {quotes.map((quote) => (
                                <TableHead key={quote.id} scope="col">
                                    <div className="grid gap-1">
                                        <span>{quote.supplier}</span>
                                        <StatusBadge
                                            tone={quoteTones[quote.status]}
                                        >
                                            {quote.status_label}
                                        </StatusBadge>
                                    </div>
                                </TableHead>
                            ))}
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {lines.map((line) => (
                            <TableRow key={line.id}>
                                <TableCell>
                                    <div className="font-medium">
                                        {line.item}
                                    </div>
                                    <div className="text-xs text-muted-foreground tabular-nums">
                                        {line.qty} {line.uom}
                                    </div>
                                </TableCell>
                                {line.cells.map((cell) => (
                                    <TableCell
                                        key={cell.quote_id}
                                        className={cn(
                                            'tabular-nums',
                                            cell.best &&
                                                'bg-green-50 dark:bg-green-500/10',
                                        )}
                                    >
                                        {cell.quoted ? (
                                            <div className="grid gap-0.5">
                                                <span className="font-medium">
                                                    {cell.php_unit_price ===
                                                    null
                                                        ? '—'
                                                        : '₱' +
                                                          cell.php_unit_price}{' '}
                                                    {cell.best && (
                                                        <Badge variant="outline">
                                                            Best
                                                        </Badge>
                                                    )}
                                                </span>
                                                {cell.unit_price !== null &&
                                                    !cell.unit_price.endsWith(
                                                        ' PHP',
                                                    ) && (
                                                        <span className="text-xs text-muted-foreground">
                                                            quoted{' '}
                                                            {cell.unit_price}
                                                        </span>
                                                    )}
                                                {cell.total !== null && (
                                                    <span className="text-xs text-muted-foreground">
                                                        total ₱{cell.total}
                                                    </span>
                                                )}
                                                {cell.min_qty !== null && (
                                                    <span className="text-xs text-muted-foreground">
                                                        min {cell.min_qty}
                                                        {cell.above_need
                                                            ? ' · above need'
                                                            : ''}
                                                    </span>
                                                )}
                                            </div>
                                        ) : (
                                            <span className="text-muted-foreground">
                                                No quote
                                            </span>
                                        )}
                                    </TableCell>
                                ))}
                            </TableRow>
                        ))}
                        {can.view_prices && (
                            <TableRow className="bg-muted/30 font-medium">
                                <TableCell>Total (PHP)</TableCell>
                                {quotes.map((quote) => (
                                    <TableCell
                                        key={quote.id}
                                        className="tabular-nums"
                                    >
                                        {quote.total === null
                                            ? '—'
                                            : '₱' + quote.total}
                                        {!quote.complete && (
                                            <div className="text-xs font-normal text-muted-foreground">
                                                does not cover every item
                                            </div>
                                        )}
                                    </TableCell>
                                ))}
                            </TableRow>
                        )}
                        <TableRow>
                            <TableCell>Lead time</TableCell>
                            {quotes.map((quote) => (
                                <TableCell
                                    key={quote.id}
                                    className={cn(
                                        'tabular-nums',
                                        quote.best_lead_time &&
                                            'bg-green-50 dark:bg-green-500/10',
                                    )}
                                >
                                    {days(quote.lead_time_days)}{' '}
                                    {quote.best_lead_time && (
                                        <Badge variant="outline">Best</Badge>
                                    )}
                                </TableCell>
                            ))}
                        </TableRow>
                        <TableRow>
                            <TableCell>Payment terms</TableCell>
                            {quotes.map((quote) => (
                                <TableCell
                                    key={quote.id}
                                    className="tabular-nums"
                                >
                                    {days(quote.payment_terms_days)}
                                </TableCell>
                            ))}
                        </TableRow>
                        <TableRow>
                            <TableCell>Valid until</TableCell>
                            {quotes.map((quote) => (
                                <TableCell
                                    key={quote.id}
                                    className="tabular-nums"
                                >
                                    {formatDate(quote.valid_until)}
                                    {quote.expired && (
                                        <span className="text-destructive">
                                            {' '}
                                            · expired
                                        </span>
                                    )}
                                </TableCell>
                            ))}
                        </TableRow>
                        <TableRow>
                            <TableCell>Currency</TableCell>
                            {quotes.map((quote) => (
                                <TableCell
                                    key={quote.id}
                                    className="tabular-nums"
                                >
                                    {quote.currency}
                                    {quote.currency !== 'PHP' &&
                                        ' @ ' + quote.fx_rate}
                                </TableCell>
                            ))}
                        </TableRow>
                        <TableRow>
                            <TableCell />
                            {quotes.map((quote) => (
                                <TableCell key={quote.id}>
                                    {quote.can_award && (
                                        <ConfirmButton
                                            label="Award"
                                            title={
                                                'Award ' +
                                                rfq.number +
                                                ' to ' +
                                                quote.supplier +
                                                '?'
                                            }
                                            description="A draft purchase order is created with the quoted prices. The other replies are marked as not awarded."
                                            onConfirm={() =>
                                                router.post(
                                                    award(rfq.id).url,
                                                    { quote_id: quote.id },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        />
                                    )}
                                </TableCell>
                            ))}
                        </TableRow>
                    </TableBody>
                </Table>
            </div>
        </AppLayout>
    );
}
