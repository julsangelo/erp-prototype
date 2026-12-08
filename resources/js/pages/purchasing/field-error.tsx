export default function FieldError({
    id,
    message,
}: {
    id: string;
    message?: string;
}) {
    return message ? (
        <p id={id} role="alert" className="text-xs text-destructive">
            {message}
        </p>
    ) : null;
}
