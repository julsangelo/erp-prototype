import { createInertiaApp } from '@inertiajs/react';
import { UserActionToasts } from '@/components/user-action-notice';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

void createInertiaApp({
    layout: () => UserActionToasts,
    title: (title) => (title ? `${title} - ${appName}` : appName),
    progress: {
        color: '#4B5563',
    },
});
