import type { StatusTone } from '@/components/status-badge';

export const recostStatusTones: Record<string, StatusTone> = {
    queued: 'info',
    preview: 'warning',
    posted: 'success',
    failed: 'danger',
    cancelled: 'muted',
};
