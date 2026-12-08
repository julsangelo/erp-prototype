import { useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import {
    FieldError,
    fieldStyle,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { index, store } from '@/routes/inventory/counts';
import type { Option } from '@/types/inventory';

const WHOLE = 'whole';

export default function CountsCreate({
    warehouses,
    locations,
    countTypes,
}: {
    warehouses: { id: number; code: string; name: string }[];
    locations: { id: number; warehouse_id: number; code: string }[];
    countTypes: Option[];
}) {
    const form = useForm({
        name: '',
        count_type: countTypes[1]?.value ?? 'cycle',
        warehouse_id: warehouses[0] ? String(warehouses[0].id) : '',
        location_id: WHOLE,
        counters: '',
    });
    const scopes = locations.filter(
        (location) => String(location.warehouse_id) === form.data.warehouse_id,
    );

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            warehouse_id: Number(data.warehouse_id),
            location_id:
                data.location_id === WHOLE ? null : Number(data.location_id),
        }));
        form.submit(store());
    }

    return (
        <AppLayout
            title="New stock count"
            breadcrumbs={[
                { label: 'Inventory' },
                { label: 'Stock counts', href: index().url },
                { label: 'New count' },
            ]}
        >
            <PageHeader
                title="New stock count"
                subtitle="The snapshot of expected quantities is taken when you start the count."
            />
            <form
                onSubmit={submit}
                className="grid max-w-xl gap-4 rounded-md border border-border p-5"
            >
                <div className="grid gap-1.5">
                    <Label htmlFor="name">Name</Label>
                    <Input
                        id="name"
                        className={fieldStyle}
                        value={form.data.name}
                        onChange={(event) =>
                            form.setData('name', event.target.value)
                        }
                        aria-invalid={!!form.errors.name}
                        placeholder="Cycle count: packaging zone"
                    />
                    <FieldError message={form.errors.name} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="count_type">Type</Label>
                    <SelectBox
                        id="count_type"
                        value={form.data.count_type}
                        onChange={(value) => form.setData('count_type', value)}
                        options={countTypes}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="warehouse_id">Warehouse</Label>
                    <SelectBox
                        id="warehouse_id"
                        value={form.data.warehouse_id}
                        onChange={(value) =>
                            form.setData((data) => ({
                                ...data,
                                warehouse_id: value,
                                location_id: WHOLE,
                            }))
                        }
                        options={warehouses.map((warehouse) => ({
                            value: String(warehouse.id),
                            label: warehouse.code + ' · ' + warehouse.name,
                        }))}
                        invalid={!!form.errors.warehouse_id}
                    />
                    <FieldError message={form.errors.warehouse_id} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="location_id">Zone or bin</Label>
                    <SelectBox
                        id="location_id"
                        value={form.data.location_id}
                        onChange={(value) => form.setData('location_id', value)}
                        options={[
                            { value: WHOLE, label: 'Whole warehouse' },
                            ...scopes.map((location) => ({
                                value: String(location.id),
                                label: location.code + ' (and below)',
                            })),
                        ]}
                        invalid={!!form.errors.location_id}
                    />
                    <FieldError message={form.errors.location_id} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="counters">Counters</Label>
                    <Input
                        id="counters"
                        className={fieldStyle}
                        value={form.data.counters}
                        onChange={(event) =>
                            form.setData('counters', event.target.value)
                        }
                        placeholder="A. Cruz, R. Lim"
                    />
                </div>
                <div>
                    <Button type="submit" disabled={form.processing}>
                        Create count
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}
