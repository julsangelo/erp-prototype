import type { StatusTone } from '@/components/status-badge';
import type { AgreementStatus, QuoteStatus, RfqStatus } from '@/types/sourcing';

export const rfqTones: Record<RfqStatus, StatusTone> = {
    draft: 'draft',
    sent: 'info',
    closed: 'warning',
    awarded: 'success',
    cancelled: 'muted',
};

export const quoteTones: Record<QuoteStatus, StatusTone> = {
    invited: 'muted',
    replied: 'info',
    declined: 'danger',
    awarded: 'success',
    lost: 'muted',
};

export const agreementTones: Record<AgreementStatus, StatusTone> = {
    draft: 'draft',
    active: 'success',
    closed: 'muted',
};
