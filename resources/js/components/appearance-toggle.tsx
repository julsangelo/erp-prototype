import { useSyncExternalStore } from 'react';
import { Button } from '@/components/ui/button';

type Appearance = 'light' | 'dark';

function subscribeToAppearance(onChange: () => void) {
    const observer = new MutationObserver(onChange);
    observer.observe(document.documentElement, { attributeFilter: ['class'] });

    return () => observer.disconnect();
}

function getAppearance(): Appearance {
    return document.documentElement.classList.contains('dark')
        ? 'dark'
        : 'light';
}

function setAppearance(appearance: Appearance) {
    document.documentElement.classList.toggle('dark', appearance === 'dark');

    try {
        window.localStorage.setItem('appearance', appearance);
    } catch {
        // The current page can still change appearance when storage is blocked.
    }
}

export default function AppearanceToggle() {
    const appearance = useSyncExternalStore(
        subscribeToAppearance,
        getAppearance,
        () => 'light',
    );

    return (
        <div
            role="group"
            aria-label="Appearance"
            className="flex items-center rounded-full border border-border bg-card p-0.5"
        >
            <Button
                type="button"
                variant={appearance === 'light' ? 'default' : 'ghost'}
                size="icon"
                className="size-8 rounded-full"
                aria-label="Light mode"
                aria-pressed={appearance === 'light'}
                onClick={() => setAppearance('light')}
            >
                <svg
                    aria-hidden="true"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    strokeWidth="1.5"
                    strokeLinecap="round"
                >
                    <circle cx="12" cy="12" r="4" />
                    <path d="M12 2v2m0 16v2M2 12h2m16 0h2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4m0-14.2-1.4 1.4M6.3 17.7l-1.4 1.4" />
                </svg>
            </Button>
            <Button
                type="button"
                variant={appearance === 'dark' ? 'default' : 'ghost'}
                size="icon"
                className="size-8 rounded-full"
                aria-label="Dark mode"
                aria-pressed={appearance === 'dark'}
                onClick={() => setAppearance('dark')}
            >
                <svg
                    aria-hidden="true"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    strokeWidth="1.5"
                    strokeLinejoin="round"
                >
                    <path d="M20.9 13.3A9 9 0 0 1 10.7 3.1 9 9 0 1 0 20.9 13.3Z" />
                </svg>
            </Button>
        </div>
    );
}
