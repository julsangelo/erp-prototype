import { Form } from '@inertiajs/react';
import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    download,
    store,
    update,
} from '@/routes/hr/employees/private/documents';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';

export type ChecklistDocument = {
    id: number;
    category: string;
    is_required: boolean;
    received_on: string | null;
    mime_type: string | null;
    size_bytes: number | null;
};

const requirements = { '1': 'Required', '0': 'Optional' };
const fileTypes: Record<string, string> = {
    'application/pdf': 'PDF',
    'image/jpeg': 'JPEG',
    'image/png': 'PNG',
};

export default function EmployeeDocumentChecklist({
    employeeId,
    documents,
    categories,
    canManage,
}: {
    employeeId: number;
    documents?: ChecklistDocument[];
    categories: Record<string, string>;
    canManage: boolean;
}) {
    const [editing, setEditing] = useState<ChecklistDocument | 'new' | null>(
        null,
    );
    const currentDocument = editing === 'new' ? null : editing;

    return (
        <Card>
            <CardHeader>
                <CardTitle>Document checklist</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4">
                {documents &&
                    (documents.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No checklist items yet.
                        </p>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Category</TableHead>
                                    <TableHead>Requirement</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead>File</TableHead>
                                    <TableHead>Actions</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {documents.map((document) => (
                                    <TableRow key={document.id}>
                                        <TableCell>
                                            {categories[document.category]}
                                        </TableCell>
                                        <TableCell>
                                            {document.is_required
                                                ? 'Required'
                                                : 'Optional'}
                                        </TableCell>
                                        <TableCell>
                                            <Badge
                                                variant={
                                                    document.received_on
                                                        ? 'secondary'
                                                        : 'outline'
                                                }
                                            >
                                                {document.received_on
                                                    ? 'Received'
                                                    : 'Pending'}
                                            </Badge>
                                        </TableCell>
                                        <TableCell>
                                            {document.received_on &&
                                            document.size_bytes !== null &&
                                            document.mime_type ? (
                                                <div className="grid gap-1">
                                                    <span>
                                                        {
                                                            fileTypes[
                                                                document
                                                                    .mime_type
                                                            ]
                                                        }{' '}
                                                        ·{' '}
                                                        {Math.ceil(
                                                            document.size_bytes /
                                                                1024,
                                                        )}{' '}
                                                        KB
                                                    </span>
                                                    <span className="text-xs text-muted-foreground">
                                                        {document.received_on}
                                                    </span>
                                                </div>
                                            ) : (
                                                '—'
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <div className="flex gap-2">
                                                {document.received_on && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        asChild
                                                    >
                                                        <a
                                                            href={download.url([
                                                                employeeId,
                                                                document.id,
                                                            ])}
                                                        >
                                                            Download
                                                        </a>
                                                    </Button>
                                                )}
                                                {canManage && (
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setEditing(document)
                                                        }
                                                    >
                                                        Edit
                                                    </Button>
                                                )}
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    ))}
                {canManage &&
                    (editing ? (
                        <Form
                            key={currentDocument?.id ?? 'new'}
                            {...(currentDocument
                                ? update.form([employeeId, currentDocument.id])
                                : store.form(employeeId))}
                            errorBag="employeeDocuments"
                            options={{ preserveScroll: true }}
                            onSuccess={() => setEditing(null)}
                            className="grid gap-4 rounded-md border p-4"
                        >
                            {({ errors, processing }) => (
                                <>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        {currentDocument ? (
                                            <div className="grid gap-2">
                                                <p className="text-sm text-muted-foreground">
                                                    Category
                                                </p>
                                                <p className="text-sm">
                                                    {
                                                        categories[
                                                            currentDocument
                                                                .category
                                                        ]
                                                    }
                                                </p>
                                            </div>
                                        ) : (
                                            <ConfigurationSelect
                                                name="category"
                                                label="Category"
                                                options={categories}
                                                error={errors.category}
                                            />
                                        )}
                                        <ConfigurationSelect
                                            name="is_required"
                                            label="Requirement"
                                            value={
                                                currentDocument &&
                                                !currentDocument.is_required
                                                    ? '0'
                                                    : '1'
                                            }
                                            options={requirements}
                                            error={errors.is_required}
                                        />
                                        {!currentDocument?.received_on && (
                                            <ConfigurationInput
                                                name="file"
                                                label="File (optional, up to 10 MB)"
                                                type="file"
                                                accept=".pdf,.jpg,.jpeg,.png"
                                                aria-description="PDF, JPEG or PNG"
                                                error={errors.file}
                                            />
                                        )}
                                    </div>
                                    <div className="flex flex-wrap gap-2">
                                        <Button disabled={processing}>
                                            Save checklist item
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            disabled={processing}
                                            onClick={() => setEditing(null)}
                                        >
                                            Cancel
                                        </Button>
                                    </div>
                                </>
                            )}
                        </Form>
                    ) : (
                        <Button
                            variant="outline"
                            className="justify-self-start"
                            onClick={() => setEditing('new')}
                        >
                            Add checklist item
                        </Button>
                    ))}
            </CardContent>
        </Card>
    );
}
