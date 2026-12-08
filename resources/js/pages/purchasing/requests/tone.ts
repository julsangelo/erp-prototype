import type { StatusTone } from '@/components/status-badge';

export const requestTone: Record<string, StatusTone> = {
    draft: 'draft',
    for_approval: 'warning',
    approved: 'success',
    converted: 'info',
    closed: 'muted',
    cancelled: 'muted',
};
