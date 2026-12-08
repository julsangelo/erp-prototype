import { usePage } from '@inertiajs/react';

export function useCan(): (key: string) => boolean {
    const { props } = usePage();
    const permissions = props.auth?.permissions ?? [];

    return (key) => permissions.includes(key);
}

export function useFeature(): (key: string) => boolean {
    const { props } = usePage();

    return (key) => props.features?.[key] === true;
}
