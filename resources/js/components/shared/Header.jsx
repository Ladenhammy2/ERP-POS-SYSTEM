import React, { useEffect, useState, useRef } from 'react';
import axios from 'axios';
import { Menu, Bell, CheckCheck, Video, X, User, Lock, LogOut, ChevronDown, ShoppingCart, Calendar, Clock, ArrowLeft, Globe, Check } from 'lucide-react';
import ChangePasswordModal from './ChangePasswordModal';
import ScientificCalculator from './ScientificCalculator';
import { useDateFormatter } from './useDateFormatter';
import { useLocale } from './LocaleProvider';

export default function Header({ title = 'Dashboard', titleIcon: TitleIcon = null, onToggleSidebar, onToggleMobileSidebar, user, onNotificationClick = null, onNavigate = null, onLogout = null, posButtonKey = null, onBack = null }) {
    const [notifications, setNotifications] = useState([]);
    const [unreadCount, setUnreadCount] = useState(0);
    const [showDropdown, setShowDropdown] = useState(false);
    const [showUserDropdown, setShowUserDropdown] = useState(false);
    const [showPasswordModal, setShowPasswordModal] = useState(false);
    const [loadingNotifs, setLoadingNotifs] = useState(false);
    const dropdownRef = useRef(null);
    const userDropdownRef = useRef(null);
    const { formatDateWithDay, formatTime } = useDateFormatter();
    const { t, locale, locales, enabled: langEnabled, setLocale } = useLocale();
    const [showLangSub, setShowLangSub] = useState(false);
    const [now, setNow] = useState(new Date());

    useEffect(() => {
        const interval = setInterval(() => setNow(new Date()), 1000);
        return () => clearInterval(interval);
    }, []);

    const fetchNotifications = async () => {
        try {
            const res = await axios.get('api/notifications');
            setNotifications(res.data.data || []);
            setUnreadCount(res.data.unread_count || 0);
        } catch {
            // silent fail
        }
    };

    useEffect(() => {
        fetchNotifications();
        const interval = setInterval(fetchNotifications, 30000);
        // Mobile push: refresh on arrival, open the bell when tapped.
        const onRefresh = () => fetchNotifications();
        const onOpen = () => { fetchNotifications(); setShowDropdown(true); };
        window.addEventListener('app:notifications-refresh', onRefresh);
        window.addEventListener('app:notifications-open', onOpen);
        return () => {
            clearInterval(interval);
            window.removeEventListener('app:notifications-refresh', onRefresh);
            window.removeEventListener('app:notifications-open', onOpen);
        };
    }, []);

    useEffect(() => {
        const handleClickOutside = (e) => {
            if (dropdownRef.current && !dropdownRef.current.contains(e.target)) {
                setShowDropdown(false);
            }
            if (userDropdownRef.current && !userDropdownRef.current.contains(e.target)) {
                setShowUserDropdown(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const handleMarkAsRead = async (id) => {
        try {
            await axios.post(`api/notifications/${id}/read`);
            setNotifications((prev) => prev.map((n) => n.id === id ? { ...n, read_at: new Date().toISOString() } : n));
            setUnreadCount((prev) => Math.max(0, prev - 1));
        } catch {
            // silent fail
        }
    };

    const handleMarkAllAsRead = async () => {
        try {
            await axios.post('api/notifications/read-all');
            setNotifications((prev) => prev.map((n) => ({ ...n, read_at: new Date().toISOString() })));
            setUnreadCount(0);
        } catch {
            // silent fail
        }
    };

    const handleNotificationClick = (n) => {
        if (n.data?.meeting_id && onNotificationClick) {
            onNotificationClick(n);
        }
        if (!n.read_at) {
            handleMarkAsRead(n.id);
        }
        setShowDropdown(false);
    };

    const handleProfileClick = () => {
        setShowUserDropdown(false);
        const profileKey = user?.is_employee ? 'portal_profile' : 'admin_profile';
        onNavigate?.(profileKey);
    };

    const handlePasswordClick = () => {
        setShowUserDropdown(false);
        setShowPasswordModal(true);
    };

    const handleLogoutClick = () => {
        setShowUserDropdown(false);
        onLogout?.();
    };

    const formatTimeAgo = (dateStr) => {
        if (!dateStr) return '';
        const date = new Date(dateStr);
        const diff = Date.now() - date.getTime();
        const mins = Math.floor(diff / 60000);
        if (mins < 1) return t('just now');
        if (mins < 60) return t('{n}m ago', { n: mins });
        const hours = Math.floor(mins / 60);
        if (hours < 24) return t('{n}h ago', { n: hours });
        const days = Math.floor(hours / 24);
        return t('{n}d ago', { n: days });
    };

    return (
        <header className="h-16 bg-white dark:bg-slate-900 border-b border-gray-200 dark:border-slate-800 flex items-center justify-between px-4 lg:px-6">
            <div className="flex items-center gap-3 min-w-0">
                <button
                    onClick={onToggleSidebar}
                    className="hidden lg:flex p-2 text-gray-500 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 rounded-lg transition"
                >
                    <Menu className="w-5 h-5" />
                </button>
                {onBack && (
                    <button
                        onClick={onBack}
                        className="p-2 -ms-1 text-gray-500 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 rounded-lg transition flex-shrink-0"
                        title={t('Back')}
                    >
                        <ArrowLeft className="w-5 h-5 rtl:-scale-x-100" />
                    </button>
                )}
                {TitleIcon && (
                    <span className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center flex-shrink-0">
                        <TitleIcon className="w-4 h-4 text-slate-500 dark:text-slate-400" />
                    </span>
                )}
                <h1 className="text-base sm:text-lg font-semibold text-gray-800 dark:text-white truncate">{t(title)}</h1>
            </div>

            <div className="flex items-center gap-3">
                {posButtonKey && (user?.permissions || []).includes('pos_terminal.view') && (
                    <button
                        onClick={() => onNavigate?.(posButtonKey)}
                        className="hidden lg:inline-flex items-center gap-2 px-3 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition"
                    >
                        <ShoppingCart className="w-4 h-4" />
                        POS
                    </button>
                )}
                {/* Live Date & Time */}
                <div className="hidden md:flex items-center gap-3 px-3 py-1.5 rounded-lg bg-gray-50 dark:bg-slate-800/60 border border-gray-100 dark:border-slate-800">
                    <div className="flex items-center gap-1.5 text-gray-600 dark:text-slate-300">
                        <Calendar className="w-4 h-4 text-indigo-500" />
                        <span className="text-xs font-medium">{formatDateWithDay(now)}</span>
                    </div>
                    <div className="w-px h-4 bg-gray-200 dark:bg-slate-700" />
                    <div className="flex items-center gap-1.5 text-gray-600 dark:text-slate-300">
                        <Clock className="w-4 h-4 text-indigo-500" />
                        <span className="text-xs font-mono font-semibold tabular-nums">{formatTime(now)}</span>
                    </div>
                </div>
                {/* Scientific Calculator */}
                <ScientificCalculator />
                {/* Notifications */}
                <div className="relative" ref={dropdownRef}>
                    <button
                        onClick={() => {
                            setShowDropdown((prev) => !prev);
                            if (!showDropdown && unreadCount > 0) {
                                // don't auto-mark, just open
                            }
                        }}
                        className="relative p-2 text-gray-500 dark:text-slate-300 hover:bg-gray-100 dark:hover:bg-slate-800 rounded-lg transition"
                        title={t('Notifications')}
                    >
                        <Bell className="w-5 h-5" />
                        {unreadCount > 0 && (
                            <span className="absolute top-0.5 end-0.5 min-w-[18px] h-[18px] px-1 bg-red-500 text-white text-[10px] font-bold rounded-full flex items-center justify-center">
                                {unreadCount > 9 ? '9+' : unreadCount}
                            </span>
                        )}
                    </button>

                    {showDropdown && (
                        <div className="fixed left-3 right-3 top-16 z-50 sm:absolute sm:left-auto sm:end-0 sm:right-auto sm:top-auto sm:mt-2 sm:w-80 bg-white dark:bg-slate-900 border border-gray-200 dark:border-slate-700 rounded-xl shadow-lg overflow-hidden">
                            <div className="flex items-center justify-between px-4 py-3 border-b border-gray-100 dark:border-slate-800">
                                <span className="text-sm font-semibold text-gray-700 dark:text-slate-200">{t('Notifications')}</span>
                                {unreadCount > 0 && (
                                    <button
                                        onClick={handleMarkAllAsRead}
                                        className="text-xs text-indigo-600 dark:text-indigo-400 hover:underline flex items-center gap-1"
                                    >
                                        <CheckCheck className="w-3.5 h-3.5" /> {t('Mark all read')}
                                    </button>
                                )}
                            </div>

                            <div className="max-h-80 overflow-y-auto">
                                {loadingNotifs ? (
                                    <p className="px-4 py-6 text-sm text-gray-400 text-center">{t('Loading...')}</p>
                                ) : notifications.length === 0 ? (
                                    <div className="px-4 py-8 text-center">
                                        <Bell className="w-8 h-8 mx-auto text-gray-300 dark:text-slate-700 mb-2" />
                                        <p className="text-sm text-gray-400 dark:text-slate-500">{t('No notifications yet.')}</p>
                                    </div>
                                ) : (
                                    notifications.map((n) => {
                                        const isMeeting = n.data?.title && n.data?.meeting_date;
                                        const isUnread = !n.read_at;
                                        const isClickable = isMeeting && onNotificationClick;
                                        return (
                                            <div
                                                key={n.id}
                                                onClick={() => isClickable && handleNotificationClick(n)}
                                                className={`px-4 py-3 border-b border-gray-50 dark:border-slate-800/50 transition ${isClickable ? 'cursor-pointer hover:bg-gray-50 dark:hover:bg-slate-800/50' : ''} ${isUnread ? 'bg-indigo-50/40 dark:bg-indigo-900/10' : ''}`}
                                            >
                                                <div className="flex items-start gap-2">
                                                    {isMeeting && (
                                                        <Video className="w-4 h-4 text-blue-500 mt-0.5 flex-shrink-0" />
                                                    )}
                                                    <div className="flex-1 min-w-0">
                                                        <p className="text-sm font-medium text-gray-700 dark:text-slate-200 truncate">
                                                            {n.data?.is_completed
                                                                ? t('Meeting Completed:') + ' '
                                                                : n.data?.is_started
                                                                ? t('Meeting Started:') + ' '
                                                                : n.data?.is_reminder && n.data?.reminder_type === '30m'
                                                                ? t('Starting in 30 min:') + ' '
                                                                : n.data?.is_reminder && n.data?.reminder_type === '1h'
                                                                ? t('Starting in 1 hour:') + ' '
                                                                : n.data?.is_reminder ? t('Reminder:') + ' '
                                                                : ''}{n.data?.title || t('Notification')}
                                                        </p>
                                                        {n.data?.meeting_date && (
                                                            <p className="text-xs text-gray-400 dark:text-slate-500 mt-0.5">
                                                                {n.data.meeting_date} · {n.data.start_time} – {n.data.end_time}
                                                            </p>
                                                        )}
                                                        {n.data?.organizer && (
                                                            <p className="text-xs text-gray-400 dark:text-slate-500">
                                                                {t('Organizer:')} {n.data.organizer}
                                                            </p>
                                                        )}
                                                        <p className="text-xs text-gray-300 dark:text-slate-600 mt-1">
                                                            {formatTimeAgo(n.created_at)}
                                                            {isClickable && <span className="ms-2 text-indigo-500">{t('Click to view →')}</span>}
                                                        </p>
                                                    </div>
                                                    {isUnread && (
                                                        <button
                                                            onClick={(e) => { e.stopPropagation(); handleMarkAsRead(n.id); }}
                                                            className="flex-shrink-0 p-1 text-gray-400 hover:text-indigo-600 dark:hover:text-indigo-400 transition"
                                                            title={t('Mark as read')}
                                                        >
                                                            <X className="w-3.5 h-3.5" />
                                                        </button>
                                                    )}
                                                </div>
                                            </div>
                                        );
                                    })
                                )}
                            </div>
                        </div>
                    )}
                </div>

                {/* User Avatar Dropdown */}
                <div className="relative" ref={userDropdownRef}>
                    <button
                        onClick={() => setShowUserDropdown((prev) => !prev)}
                        className="flex items-center gap-2 ps-3 pe-2 py-1.5 border-s border-gray-200 dark:border-slate-800 hover:bg-gray-100 dark:hover:bg-slate-800 rounded-lg transition"
                    >
                        <div className="w-8 h-8 bg-indigo-100 dark:bg-indigo-900/40 rounded-full flex items-center justify-center flex-shrink-0">
                            <span className="text-sm font-semibold text-indigo-600 dark:text-indigo-300">
                                {user?.name?.charAt(0).toUpperCase() || 'U'}
                            </span>
                        </div>
                        <div className="hidden sm:block text-start">
                            <p className="text-sm font-medium text-gray-700 dark:text-slate-200 leading-tight">{user?.name || 'User'}</p>
                            <p className="text-xs text-gray-400 dark:text-slate-400 leading-tight">{user?.email || ''}</p>
                        </div>
                        <ChevronDown className={`w-4 h-4 text-gray-400 transition-transform ${showUserDropdown ? 'rotate-180' : ''}`} />
                    </button>

                    {showUserDropdown && (
                        <div className="absolute end-0 mt-2 w-56 bg-white dark:bg-slate-900 border border-gray-200 dark:border-slate-700 rounded-xl shadow-lg z-50 overflow-hidden">
                            {/* User info header */}
                            <div className="px-4 py-3 border-b border-gray-100 dark:border-slate-800">
                                <p className="text-sm font-semibold text-gray-700 dark:text-slate-200 truncate">{user?.name || 'User'}</p>
                                <p className="text-xs text-gray-400 dark:text-slate-500 truncate">{user?.email || ''}</p>
                                <span className="inline-flex mt-1 px-2 py-0.5 text-[10px] font-medium rounded-full bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300 capitalize">
                                    {user?.role || 'user'}
                                </span>
                            </div>

                            {/* Menu items */}
                            <div className="py-1">
                                <button
                                    onClick={handleProfileClick}
                                    className="w-full flex items-center gap-3 px-4 py-2.5 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                                >
                                    <User className="w-4 h-4 text-gray-400" />
                                    {t('Profile')}
                                </button>
                                <button
                                    onClick={handlePasswordClick}
                                    className="w-full flex items-center gap-3 px-4 py-2.5 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                                >
                                    <Lock className="w-4 h-4 text-gray-400" />
                                    {t('Change Password')}
                                </button>
                                {langEnabled && locales.length > 1 && (
                                    <>
                                        <button
                                            onClick={() => setShowLangSub((v) => !v)}
                                            className="w-full flex items-center gap-3 px-4 py-2.5 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                                        >
                                            <Globe className="w-4 h-4 text-gray-400" />
                                            <span className="flex-1 text-start">{t('Language')}</span>
                                            <span className="text-xs text-gray-400">{locales.find((l) => l.code === locale)?.native || locale}</span>
                                            <ChevronDown className={`w-3.5 h-3.5 text-gray-400 transition-transform ${showLangSub ? 'rotate-180' : ''}`} />
                                        </button>
                                        {showLangSub && (
                                            <div className="py-0.5">
                                                {locales.map((l) => (
                                                    <button
                                                        key={l.code}
                                                        onClick={() => { setShowLangSub(false); setShowUserDropdown(false); setLocale(l.code); }}
                                                        className="w-full flex items-center gap-3 px-4 ps-11 py-2 text-sm text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                                                    >
                                                        <span className="flex-1 text-start">{l.native}</span>
                                                        {l.code === locale && <Check className="w-4 h-4 text-indigo-600 dark:text-indigo-400" />}
                                                    </button>
                                                ))}
                                            </div>
                                        )}
                                    </>
                                )}
                                <div className="border-t border-gray-100 dark:border-slate-800 my-1" />
                                <button
                                    onClick={handleLogoutClick}
                                    className="w-full flex items-center gap-3 px-4 py-2.5 text-sm text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                                >
                                    <LogOut className="w-4 h-4 rtl:-scale-x-100" />
                                    {t('Log out')}
                                </button>
                            </div>
                        </div>
                    )}
                </div>
            </div>

            {/* Change Password Modal */}
            <ChangePasswordModal isOpen={showPasswordModal} onClose={() => setShowPasswordModal(false)} />
        </header>
    );
}
