import { useForm } from '@inertiajs/react';
import { Fragment, useMemo, useState } from 'react';
import type { SubmitEvent } from 'react';
import {
    Card,
    CheckboxField,
    codeCell,
    ErrorNotice,
    SetupShell,
    tableHead,
} from '@/components/inventory/settings-nav';
import {
    ConfirmButton,
    FieldError,
    fieldStyle,
    numCell,
    SelectBox,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    deactivate,
    store as storeLocation,
    update as updateLocation,
} from '@/routes/inventory/locations';
import {
    store as storeWarehouse,
    update as updateWarehouse,
} from '@/routes/inventory/warehouses';

type Worksite = { id: number; code: string; name: string };

type WarehouseRow = {
    id: number;
    code: string;
    name: string;
    address: string | null;
    worksite_id: number | null;
    status: string;
    locked: boolean;
    stock_lines: number;
    value: string | null;
};

type LocationRow = {
    id: number;
    warehouse_id: number;
    parent_id: number | null;
    code: string;
    segment: string;
    name: string;
    type: string;
    type_label: string;
    is_bin: boolean;
    is_quarantine: boolean;
    status: string;
    depth: number;
    has_children: boolean;
    locked: boolean;
    stock_lines: number;
    value: string | null;
};

type VirtualRow = {
    id: number;
    code: string;
    name: string;
    type_label: string;
};

type Selection =
    | { kind: 'warehouse'; id: number }
    | { kind: 'location'; id: number }
    | { kind: 'new-warehouse' }
    | { kind: 'new-location'; warehouseId?: number; parentId?: number }
    | null;

function stockLabel(row: { stock_lines: number; value: string | null }) {
    if (row.stock_lines === 0) {
        return '—';
    }

    return row.value !== null
        ? row.value
        : row.stock_lines + (row.stock_lines === 1 ? ' item' : ' items');
}

export default function Warehouses({
    warehouses,
    worksites,
    locations,
    virtualLocations,
    types,
}: {
    warehouses: WarehouseRow[];
    worksites: Worksite[];
    locations: LocationRow[];
    virtualLocations: VirtualRow[];
    types: { value: string; label: string }[];
    canSeeCosts: boolean;
}) {
    const [selection, setSelection] = useState<Selection>(null);
    const [search, setSearch] = useState('');
    const [collapsed, setCollapsed] = useState<Set<string>>(new Set());

    const term = search.trim().toLowerCase();
    const matches = (row: { code: string; name: string }) =>
        term === '' ||
        row.code.toLowerCase().includes(term) ||
        row.name.toLowerCase().includes(term);

    const byId = useMemo(
        () => new Map(locations.map((row) => [row.id, row])),
        [locations],
    );

    function hiddenByCollapse(row: LocationRow) {
        if (collapsed.has('w' + row.warehouse_id)) {
            return true;
        }

        let parent =
            row.parent_id === null ? undefined : byId.get(row.parent_id);

        while (parent) {
            if (collapsed.has('l' + parent.id)) {
                return true;
            }

            parent =
                parent.parent_id === null
                    ? undefined
                    : byId.get(parent.parent_id);
        }

        return false;
    }

    function toggle(key: string) {
        setCollapsed((current) => {
            const next = new Set(current);

            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }

            return next;
        });
    }

    const selectedWarehouse =
        selection?.kind === 'warehouse'
            ? warehouses.find((row) => row.id === selection.id)
            : undefined;
    const selectedLocation =
        selection?.kind === 'location'
            ? locations.find((row) => row.id === selection.id)
            : undefined;

    return (
        <SetupShell
            title="Warehouses & locations"
            current="warehouses"
            subtitle="Warehouses, zones and bins as one tree. Codes are full paths, e.g. VAL/RM/A-01."
            actions={
                <>
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setSelection({ kind: 'new-warehouse' })}
                    >
                        New warehouse
                    </Button>
                    <Button
                        size="sm"
                        disabled={warehouses.length === 0}
                        onClick={() =>
                            setSelection({
                                kind: 'new-location',
                                warehouseId: selectedWarehouse?.id,
                                parentId:
                                    selectedLocation && !selectedLocation.is_bin
                                        ? selectedLocation.id
                                        : undefined,
                            })
                        }
                    >
                        New location
                    </Button>
                </>
            }
        >
            <ErrorNotice fields={['location']} />
            <div className="flex flex-wrap items-center gap-2">
                <Label htmlFor="location-search" className="sr-only">
                    Search code or name
                </Label>
                <Input
                    id="location-search"
                    type="search"
                    placeholder="Search code or name…"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    className="h-10 max-w-sm flex-1"
                />
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => setCollapsed(new Set())}
                >
                    Expand all
                </Button>
            </div>

            <div className="rounded-md border border-border">
                <Table aria-label="Warehouse locations">
                    <TableHeader className={tableHead}>
                        <TableRow>
                            <TableHead scope="col">Location</TableHead>
                            <TableHead scope="col">Code</TableHead>
                            <TableHead scope="col">Type</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Stock
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {warehouses.map((warehouse) => {
                            const rows = locations.filter(
                                (row) =>
                                    row.warehouse_id === warehouse.id &&
                                    matches(row) &&
                                    (term !== '' || !hiddenByCollapse(row)),
                            );

                            if (
                                term !== '' &&
                                rows.length === 0 &&
                                !matches(warehouse)
                            ) {
                                return null;
                            }

                            const key = 'w' + warehouse.id;

                            return (
                                <Fragment key={warehouse.id}>
                                    <TableRow
                                        data-state={
                                            selectedWarehouse?.id ===
                                            warehouse.id
                                                ? 'selected'
                                                : undefined
                                        }
                                    >
                                        <TableCell className="font-semibold">
                                            <span className="flex items-center gap-1">
                                                <TreeToggle
                                                    open={!collapsed.has(key)}
                                                    label={warehouse.name}
                                                    onClick={() => toggle(key)}
                                                />
                                                <button
                                                    type="button"
                                                    className="text-left hover:underline"
                                                    onClick={() =>
                                                        setSelection({
                                                            kind: 'warehouse',
                                                            id: warehouse.id,
                                                        })
                                                    }
                                                >
                                                    {warehouse.name}
                                                </button>
                                                {warehouse.status !==
                                                    'active' && (
                                                    <StatusBadge tone="muted">
                                                        Inactive
                                                    </StatusBadge>
                                                )}
                                            </span>
                                        </TableCell>
                                        <TableCell className={codeCell}>
                                            {warehouse.code}
                                        </TableCell>
                                        <TableCell>Warehouse</TableCell>
                                        <TableCell className={numCell}>
                                            {stockLabel(warehouse)}
                                        </TableCell>
                                    </TableRow>
                                    {rows.map((row) => (
                                        <TableRow
                                            key={row.id}
                                            data-state={
                                                selectedLocation?.id === row.id
                                                    ? 'selected'
                                                    : undefined
                                            }
                                        >
                                            <TableCell>
                                                <span
                                                    className="flex items-center gap-1"
                                                    style={{
                                                        paddingLeft:
                                                            row.depth * 20,
                                                    }}
                                                >
                                                    {row.has_children ? (
                                                        <TreeToggle
                                                            open={
                                                                !collapsed.has(
                                                                    'l' +
                                                                        row.id,
                                                                )
                                                            }
                                                            label={row.name}
                                                            onClick={() =>
                                                                toggle(
                                                                    'l' +
                                                                        row.id,
                                                                )
                                                            }
                                                        />
                                                    ) : (
                                                        <span className="inline-block w-5" />
                                                    )}
                                                    <button
                                                        type="button"
                                                        className="text-left hover:underline"
                                                        onClick={() =>
                                                            setSelection({
                                                                kind: 'location',
                                                                id: row.id,
                                                            })
                                                        }
                                                    >
                                                        {row.name}
                                                    </button>
                                                    {row.is_quarantine && (
                                                        <StatusBadge tone="warning">
                                                            Quarantine
                                                        </StatusBadge>
                                                    )}
                                                    {row.status !==
                                                        'active' && (
                                                        <StatusBadge tone="muted">
                                                            Inactive
                                                        </StatusBadge>
                                                    )}
                                                </span>
                                            </TableCell>
                                            <TableCell className={codeCell}>
                                                {row.code}
                                            </TableCell>
                                            <TableCell>
                                                {row.type_label}
                                                {row.is_bin && ' · Bin'}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {stockLabel(row)}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </Fragment>
                            );
                        })}
                        {warehouses.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={4}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No warehouses yet.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>

            {selection?.kind === 'new-warehouse' && (
                <WarehouseForm
                    key="new"
                    worksites={worksites}
                    onDone={() => setSelection(null)}
                />
            )}
            {selectedWarehouse && (
                <WarehouseForm
                    key={'w' + selectedWarehouse.id}
                    warehouse={selectedWarehouse}
                    worksites={worksites}
                    onDone={() => setSelection(null)}
                />
            )}
            {selection?.kind === 'new-location' && (
                <LocationForm
                    key={
                        'new-' +
                        (selection.warehouseId ?? '') +
                        '-' +
                        (selection.parentId ?? '')
                    }
                    warehouses={warehouses}
                    locations={locations}
                    types={types}
                    initialWarehouseId={
                        selection.warehouseId ??
                        (selection.parentId
                            ? byId.get(selection.parentId)?.warehouse_id
                            : undefined) ??
                        warehouses[0]?.id
                    }
                    initialParentId={selection.parentId}
                    onDone={() => setSelection(null)}
                />
            )}
            {selectedLocation && (
                <LocationForm
                    key={'l' + selectedLocation.id}
                    location={selectedLocation}
                    warehouses={warehouses}
                    locations={locations}
                    types={types}
                    initialWarehouseId={selectedLocation.warehouse_id}
                    onDone={() => setSelection(null)}
                />
            )}

            <Card
                title="Virtual locations"
                labelledBy="virtual-locations"
                description="Created by the system for the outside world. Moves into or out of them change inventory value."
            >
                <div className="rounded-md border border-border">
                    <Table aria-labelledby="virtual-locations">
                        <TableHeader className={tableHead}>
                            <TableRow>
                                <TableHead scope="col">Location</TableHead>
                                <TableHead scope="col">Code</TableHead>
                                <TableHead scope="col">Type</TableHead>
                                <TableHead scope="col">Stock</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {virtualLocations.map((row) => (
                                <TableRow key={row.id}>
                                    <TableCell>
                                        <span className="flex items-center gap-2">
                                            {row.name}
                                            <StatusBadge tone="muted">
                                                System
                                            </StatusBadge>
                                        </span>
                                    </TableCell>
                                    <TableCell className={codeCell}>
                                        {row.code}
                                    </TableCell>
                                    <TableCell>{row.type_label}</TableCell>
                                    <TableCell className="text-muted-foreground">
                                        Not counted as stock
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </Card>
        </SetupShell>
    );
}

function TreeToggle({
    open,
    label,
    onClick,
}: {
    open: boolean;
    label: string;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            aria-expanded={open}
            aria-label={(open ? 'Collapse ' : 'Expand ') + label}
            onClick={onClick}
            className="inline-grid size-5 place-items-center rounded text-muted-foreground hover:bg-muted"
        >
            {open ? '▾' : '▸'}
        </button>
    );
}

function TextField({
    id,
    label,
    value,
    onChange,
    error,
    disabled,
    prefix,
    help,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    disabled?: boolean;
    prefix?: string;
    help?: string;
}) {
    return (
        <div className="grid content-start gap-1.5">
            <Label htmlFor={id}>{label}</Label>
            <div className="flex items-center gap-1">
                {prefix && (
                    <span className="font-mono text-xs text-muted-foreground">
                        {prefix}
                    </span>
                )}
                <Input
                    id={id}
                    value={value}
                    disabled={disabled}
                    aria-invalid={Boolean(error)}
                    aria-describedby={error ? id + '-error' : undefined}
                    onChange={(event) => onChange(event.target.value)}
                    className={fieldStyle}
                />
            </div>
            {help && <p className="text-xs text-muted-foreground">{help}</p>}
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}

function WarehouseForm({
    warehouse,
    worksites,
    onDone,
}: {
    warehouse?: WarehouseRow;
    worksites: Worksite[];
    onDone: () => void;
}) {
    const form = useForm({
        code: warehouse?.code ?? '',
        name: warehouse?.name ?? '',
        address: warehouse?.address ?? '',
        worksite_id: warehouse?.worksite_id ?? null,
        status: warehouse?.status ?? 'active',
    });

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.submit(
            warehouse ? updateWarehouse(warehouse.id) : storeWarehouse(),
            {
                preserveScroll: true,
                onSuccess: onDone,
            },
        );
    }

    return (
        <Card
            title={
                warehouse
                    ? warehouse.code + ' · ' + warehouse.name
                    : 'New warehouse'
            }
            labelledBy="warehouse-form"
            description={
                warehouse?.locked
                    ? 'Codes are permanent once a move is posted.'
                    : 'Location codes start with the warehouse code.'
            }
        >
            <form onSubmit={submit} noValidate className="grid gap-4">
                <div className="grid grid-cols-[repeat(auto-fit,minmax(200px,1fr))] gap-4">
                    <TextField
                        id="warehouse-code"
                        label="Code"
                        value={form.data.code}
                        disabled={warehouse?.locked}
                        onChange={(value) =>
                            form.setData('code', value.toUpperCase())
                        }
                        error={form.errors.code}
                    />
                    <TextField
                        id="warehouse-name"
                        label="Name"
                        value={form.data.name}
                        onChange={(value) => form.setData('name', value)}
                        error={form.errors.name}
                    />
                    <TextField
                        id="warehouse-address"
                        label="Address"
                        value={form.data.address}
                        onChange={(value) => form.setData('address', value)}
                        error={form.errors.address}
                    />
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="warehouse-worksite">Worksite</Label>
                        <Select
                            value={
                                form.data.worksite_id === null
                                    ? 'none'
                                    : String(form.data.worksite_id)
                            }
                            onValueChange={(value) =>
                                form.setData(
                                    'worksite_id',
                                    value === 'none' ? null : Number(value),
                                )
                            }
                        >
                            <SelectTrigger id="warehouse-worksite">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="none">
                                    No worksite
                                </SelectItem>
                                {worksites.map((site) => (
                                    <SelectItem
                                        key={site.id}
                                        value={String(site.id)}
                                    >
                                        {site.code} · {site.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <FieldError message={form.errors.worksite_id} />
                    </div>
                    {warehouse && (
                        <div className="grid content-start gap-1.5">
                            <Label htmlFor="warehouse-status">Status</Label>
                            <SelectBox
                                id="warehouse-status"
                                value={form.data.status}
                                onChange={(value) =>
                                    form.setData('status', value)
                                }
                                options={[
                                    { value: 'active', label: 'Active' },
                                    { value: 'archived', label: 'Inactive' },
                                ]}
                                invalid={Boolean(form.errors.status)}
                                className="h-10"
                            />
                            <FieldError message={form.errors.status} />
                        </div>
                    )}
                </div>
                <div className="flex flex-wrap justify-end gap-2">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={onDone}
                    >
                        Cancel
                    </Button>
                    <Button type="submit" size="sm" disabled={form.processing}>
                        {form.processing ? 'Saving…' : 'Save'}
                    </Button>
                </div>
            </form>
        </Card>
    );
}

function LocationForm({
    location,
    warehouses,
    locations,
    types,
    initialWarehouseId,
    initialParentId,
    onDone,
}: {
    location?: LocationRow;
    warehouses: WarehouseRow[];
    locations: LocationRow[];
    types: { value: string; label: string }[];
    initialWarehouseId?: number;
    initialParentId?: number;
    onDone: () => void;
}) {
    const form = useForm({
        warehouse_id: String(initialWarehouseId ?? ''),
        parent_id: String(location?.parent_id ?? initialParentId ?? ''),
        code: location?.segment ?? '',
        name: location?.name ?? '',
        type: location?.type ?? 'internal',
        is_bin: location?.is_bin ?? false,
        is_quarantine: location?.is_quarantine ?? false,
    });
    const warehouse = warehouses.find(
        (row) => String(row.id) === form.data.warehouse_id,
    );

    // A location cannot move under itself or its own children.
    const excluded = new Set<number>();

    if (location) {
        excluded.add(location.id);

        for (const row of locations) {
            if (row.parent_id !== null && excluded.has(row.parent_id)) {
                excluded.add(row.id);
            }
        }
    }

    const parents = locations.filter(
        (row) =>
            String(row.warehouse_id) === form.data.warehouse_id &&
            !row.is_bin &&
            row.status === 'active' &&
            !excluded.has(row.id),
    );
    const parent = parents.find(
        (row) => String(row.id) === form.data.parent_id,
    );
    const prefix = (parent ? parent.code : (warehouse?.code ?? '')) + '/';

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            warehouse_id:
                data.warehouse_id === '' ? null : Number(data.warehouse_id),
            parent_id: data.parent_id === '' ? null : Number(data.parent_id),
        }));
        form.submit(location ? updateLocation(location.id) : storeLocation(), {
            preserveScroll: true,
            onSuccess: onDone,
        });
    }

    return (
        <Card
            title={
                location
                    ? location.code + ' · ' + location.name
                    : 'New location'
            }
            labelledBy="location-form"
            description="Codes are permanent once a move is posted. Deactivate instead of delete."
        >
            <form onSubmit={submit} noValidate className="grid gap-4">
                <div className="grid grid-cols-[repeat(auto-fit,minmax(200px,1fr))] gap-4">
                    {!location && (
                        <div className="grid content-start gap-1.5">
                            <Label htmlFor="location-warehouse">
                                Warehouse
                            </Label>
                            <SelectBox
                                id="location-warehouse"
                                value={form.data.warehouse_id}
                                onChange={(value) =>
                                    form.setData((data) => ({
                                        ...data,
                                        warehouse_id: value,
                                        parent_id: '',
                                    }))
                                }
                                options={warehouses
                                    .filter((row) => row.status === 'active')
                                    .map((row) => ({
                                        value: String(row.id),
                                        label: row.code + ' · ' + row.name,
                                    }))}
                                invalid={Boolean(form.errors.warehouse_id)}
                                className="h-10"
                            />
                            <FieldError message={form.errors.warehouse_id} />
                        </div>
                    )}
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="location-parent">Parent</Label>
                        <SelectBox
                            id="location-parent"
                            value={
                                form.data.parent_id === ''
                                    ? 'none'
                                    : form.data.parent_id
                            }
                            disabled={location?.locked}
                            onChange={(value) =>
                                form.setData(
                                    'parent_id',
                                    value === 'none' ? '' : value,
                                )
                            }
                            options={[
                                {
                                    value: 'none',
                                    label:
                                        (warehouse?.code ?? '') +
                                        ' · top level',
                                },
                                ...parents.map((row) => ({
                                    value: String(row.id),
                                    label: row.code + ' · ' + row.name,
                                })),
                            ]}
                            invalid={Boolean(form.errors.parent_id)}
                            className="h-10"
                        />
                        <FieldError message={form.errors.parent_id} />
                    </div>
                    <TextField
                        id="location-code"
                        label="Code"
                        prefix={prefix}
                        value={form.data.code}
                        disabled={location?.locked}
                        onChange={(value) =>
                            form.setData('code', value.toUpperCase())
                        }
                        error={form.errors.code}
                        help={
                            location?.locked
                                ? 'Locked: stock has moved here.'
                                : undefined
                        }
                    />
                    <TextField
                        id="location-name"
                        label="Name"
                        value={form.data.name}
                        onChange={(value) => form.setData('name', value)}
                        error={form.errors.name}
                    />
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="location-type">Type</Label>
                        <SelectBox
                            id="location-type"
                            value={form.data.type}
                            disabled={location?.locked}
                            onChange={(value) => form.setData('type', value)}
                            options={types}
                            invalid={Boolean(form.errors.type)}
                            className="h-10"
                        />
                        <FieldError message={form.errors.type} />
                    </div>
                </div>
                <div className="grid gap-2">
                    <CheckboxField
                        id="location-quarantine"
                        label="Quarantine: stock here is not available"
                        checked={form.data.is_quarantine}
                        onChange={(checked) =>
                            form.setData('is_quarantine', checked)
                        }
                    />
                    <CheckboxField
                        id="location-bin"
                        label="Bin (holds stock, no child locations)"
                        checked={form.data.is_bin}
                        onChange={(checked) => form.setData('is_bin', checked)}
                    />
                    <FieldError message={form.errors.is_bin} />
                </div>
                <div className="flex flex-wrap justify-end gap-2">
                    {location && location.status === 'active' && (
                        <ConfirmButton
                            label="Deactivate"
                            variant="outline"
                            title={'Deactivate ' + location.code + '?'}
                            description="It stays in history and reports but can no longer receive stock. Locations are never deleted."
                            onConfirm={() =>
                                form.submit(deactivate(location.id), {
                                    preserveScroll: true,
                                    onSuccess: onDone,
                                })
                            }
                        />
                    )}
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={onDone}
                    >
                        Cancel
                    </Button>
                    <Button type="submit" size="sm" disabled={form.processing}>
                        {form.processing ? 'Saving…' : 'Save'}
                    </Button>
                </div>
            </form>
        </Card>
    );
}
