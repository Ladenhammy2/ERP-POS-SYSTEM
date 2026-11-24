import {
    Users, Heart, Sprout, PartyPopper, Wrench, GraduationCap,
    MapPin, Monitor, Globe, FileText, Video, Image as ImageIcon,
} from 'lucide-react';
import { t } from '@app/lib/translate';

export const CATEGORIES = [
    { value: 'TeamBuilding', label: t('Team Building'), icon: Users, color: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300' },
    { value: 'Wellness', label: t('Wellness'), icon: Heart, color: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' },
    { value: 'CSR', label: t('CSR'), icon: Sprout, color: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' },
    { value: 'Social', label: t('Social'), icon: PartyPopper, color: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300' },
    { value: 'Workshop', label: t('Workshop'), icon: Wrench, color: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' },
    { value: 'Training', label: t('Training'), icon: GraduationCap, color: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300' },
];

export const LOCATION_TYPES = [
    { value: 'InPerson', label: t('In Person'), icon: MapPin },
    { value: 'Virtual', label: t('Virtual'), icon: Monitor },
    { value: 'Hybrid', label: t('Hybrid'), icon: Globe },
];

export const STATUSES = [
    { value: 'Draft', label: t('Draft'), color: 'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' },
    { value: 'Published', label: t('Published'), color: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300' },
    { value: 'Ongoing', label: t('Ongoing'), color: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' },
    { value: 'Completed', label: t('Completed'), color: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' },
    { value: 'Cancelled', label: t('Cancelled'), color: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300' },
];

export const RSVP_STATUSES = [
    { value: 'Attending', label: t('Attending'), color: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' },
    { value: 'Declined', label: t('Declined'), color: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300' },
    { value: 'Waitlisted', label: t('Waitlisted'), color: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' },
    { value: 'Interested', label: t('Interested'), color: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300' },
];

export const MEDIA_TYPES = [
    { value: 'Image', label: t('Image'), icon: ImageIcon },
    { value: 'Video', label: t('Video'), icon: Video },
    { value: 'Document', label: t('Document'), icon: FileText },
];

export function getCategoryMeta(value) {
    return CATEGORIES.find((c) => c.value === value) || CATEGORIES[0];
}

export function getLocationMeta(value) {
    return LOCATION_TYPES.find((l) => l.value === value) || LOCATION_TYPES[0];
}

export function getStatusMeta(value) {
    return STATUSES.find((s) => s.value === value) || STATUSES[0];
}

export function getRsvpMeta(value) {
    return RSVP_STATUSES.find((r) => r.value === value) || RSVP_STATUSES[0];
}
