'use client';

import { useEffect, useSyncExternalStore } from 'react';

type Theme = 'dark' | 'light';

// 처음 읽은 뒤에는 토글로만 바뀐다(OS 설정이나 다른 탭의 변경을 따라가지 않는다).
let currentTheme: Theme | null = null;
const listeners = new Set<() => void>();

function readTheme(): Theme {
    if (currentTheme) return currentTheme;
    const saved = localStorage.getItem('theme') as Theme | null;
    currentTheme =
        saved === 'dark' || saved === 'light'
            ? saved
            : window.matchMedia('(prefers-color-scheme: light)').matches
                ? 'light'
                : 'dark';
    return currentTheme;
}

function subscribe(onChange: () => void) {
    listeners.add(onChange);
    return () => {
        listeners.delete(onChange);
    };
}

function getServerTheme(): Theme {
    return 'dark';
}

/**
 * useTheme — manages dark/light mode preference.
 * Persists to localStorage, falls back to OS preference.
 * Sets data-theme attribute on <html> element.
 */
export function useTheme() {
    const theme = useSyncExternalStore(subscribe, readTheme, getServerTheme);

    useEffect(() => {
        document.documentElement.setAttribute('data-theme', readTheme());
    }, []);

    const toggleTheme = () => {
        const next: Theme = readTheme() === 'dark' ? 'light' : 'dark';
        currentTheme = next;
        document.documentElement.setAttribute('data-theme', next);
        localStorage.setItem('theme', next);
        listeners.forEach(notify => notify());
    };

    return { theme, toggleTheme };
}
