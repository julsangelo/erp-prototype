import type { Auth } from '@/types/auth';
import type { InventoryShared } from '@/types/inventory';
import type { PurchasingShared } from '@/types/purchasing';
import type { UserActionFeedback } from '@/components/user-action-notice';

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
            purchasing: PurchasingShared | null;
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}
