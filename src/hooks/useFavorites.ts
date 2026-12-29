'use client';

import { useCallback, useSyncExternalStore } from 'react';
import { CultureEvent } from '@/types';

const STORAGE_KEY = 'artfinder_favorites';
const EVENT_NAME  = 'artfinder:favorites';

export interface FavoriteEvent extends CultureEvent {
    savedAt: string;
}

const EMPTY_FAVORITES: FavoriteEvent[] = [];

// useSyncExternalStore 는 저장값이 그대로면 같은 배열을 돌려받아야 하므로 원문 기준으로 캐시한다.
let cachedRaw: string | null = null;
let cachedFavorites = EMPTY_FAVORITES;

function readStorage(): FavoriteEvent[] {
    if (typeof window === 'undefined') return EMPTY_FAVORITES;
    try {
        const raw = localStorage.getItem(STORAGE_KEY);
        if (raw === cachedRaw) return cachedFavorites;
        cachedRaw = raw;
        cachedFavorites = EMPTY_FAVORITES;
        cachedFavorites = JSON.parse(raw || '[]');
        return cachedFavorites;
    } catch {
        return EMPTY_FAVORITES;
    }
}

function subscribe(onChange: () => void) {
    window.addEventListener(EVENT_NAME, onChange);
    return () => window.removeEventListener(EVENT_NAME, onChange);
}

function getServerFavorites() {
    return EMPTY_FAVORITES;
}

function writeStorage(data: FavoriteEvent[]) {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(data));
    window.dispatchEvent(new Event(EVENT_NAME));
}

export function useFavorites() {
    const favorites = useSyncExternalStore(subscribe, readStorage, getServerFavorites);

    const isFavorite = useCallback(
        (seq: string) => favorites.some(f => f.seq === seq),
        [favorites],
    );

    const toggleFavorite = useCallback((event: CultureEvent) => {
        const current = readStorage();
        const exists  = current.some(f => f.seq === event.seq);
        const next    = exists
            ? current.filter(f => f.seq !== event.seq)
            : [{ ...event, savedAt: new Date().toISOString() }, ...current];
        writeStorage(next);
    }, []);

    return { favorites, isFavorite, toggleFavorite };
}
