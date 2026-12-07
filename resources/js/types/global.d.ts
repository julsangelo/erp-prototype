import type { Auth } from '@/types/auth';
import type { InventoryShared } from '@/types/inventory';
import type { UserActionFeedback } from '@/components/user-action-notice';
import type { NavBadgeKey } from '@/lib/navigation';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        flashDataType: {
            message?: string;
            userAction?: UserActionFeedback;
        };
        sharedPageProps: {
            name: string;
            auth: Auth;
            features: Record<string, boolean>;
            inventory: InventoryShared | null;
            navBadges: Record<NavBadgeKey, number>;
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}
