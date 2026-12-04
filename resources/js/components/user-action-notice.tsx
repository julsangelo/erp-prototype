import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import type { ReactNode } from 'react';
import { toast, Toaster } from '@/components/ui/toast';

export type UserActionFeedback = {
    type: 'success' | 'warning' | 'error';
    message: string;
};

const titles = {
    success: 'Success',
    warning: 'Warning',
    error: 'Error',
};

export function showUserActionToast({ type, message }: UserActionFeedback) {
    toast.add({
        type,
        title: titles[type],
        description: message,
        timeout: type === 'success' ? 5000 : 8000,
        priority: type === 'error' ? 'high' : 'low',
    });
}

export function UserActionToasts({ children }: { children: ReactNode }) {
    const { flash } = usePage();
    const feedback = flash.userAction;

    useEffect(() => {
        if (feedback) {
            showUserActionToast(feedback);
        }
    }, [feedback]);

    return <Toaster>{children}</Toaster>;
}
