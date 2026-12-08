import type { StatusTone } from '@/components/status-badge';
import type { LandedCostStatus } from '@/types/landed-costs';

export const landedCostTones: Record<LandedCostStatus, StatusTone> = {
    draft: 'draft',
    posted: 'success',
    cancelled: 'muted',
};
