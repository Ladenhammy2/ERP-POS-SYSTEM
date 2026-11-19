import { Sparkles, TrendingUp, Wrench, ShieldCheck } from 'lucide-react';
import SYSTEM_UPDATES_DATA from '../../../data/system-updates.json';

// Section tone → icon/chip/bullet styling, shared by the System Updates
// page and the login "what's new" modal so a published update renders
// identically in both places.
export const UPDATE_TONES = {
    new: {
        icon: Sparkles,
        chip: 'bg-teal-50 text-teal-700 dark:bg-teal-500/10 dark:text-teal-300',
        dot: 'bg-teal-500',
    },
    improved: {
        icon: TrendingUp,
        chip: 'bg-blue-50 text-blue-700 dark:bg-blue-500/10 dark:text-blue-300',
        dot: 'bg-blue-500',
    },
    fixed: {
        icon: Wrench,
        chip: 'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300',
        dot: 'bg-amber-500',
    },
    security: {
        icon: ShieldCheck,
        chip: 'bg-red-50 text-red-700 dark:bg-red-500/10 dark:text-red-300',
        dot: 'bg-red-500',
    },
};

// The release notes live in resources/data/system-updates.json — outside
// resources/js so the deploy bundle ships the file and the backend (the AI
// Assistant's system-update tools) reads the SAME source of truth at runtime.
// Edit the JSON, rebuild, deploy — page, modal and Assistant stay in lockstep.
export const SYSTEM_UPDATES = SYSTEM_UPDATES_DATA;
