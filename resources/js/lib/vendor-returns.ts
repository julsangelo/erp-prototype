import type { StatusTone } from '@/components/status-badge';
import type { VendorReturnStatus } from '@/types/vendor-returns';

export const returnTones: Record<VendorReturnStatus, StatusTone> = {
    draft: 'draft',
    for_approval: 'warning',
    approved: 'info',
    shipped: 'info',
    settled: 'success',
    cancelled: 'muted',
};
