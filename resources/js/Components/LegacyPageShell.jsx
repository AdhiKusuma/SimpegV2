import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowRight,
    Banknote,
    Bell,
    BriefcaseBusiness,
    ChevronDown,
    ChevronRight,
    ClipboardCheck,
    ClipboardList,
    FileBarChart2,
    FileText,
    GraduationCap,
    LayoutDashboard,
    LogOut,
    Menu,
    PanelLeftClose,
    PanelLeftOpen,
    Palette,
    Search,
    Settings2,
    ShieldAlert,
    SlidersHorizontal,
    RefreshCw,
    UserRound,
    UsersRound,
    X,
} from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { Button } from '../Components/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '../Components/ui/collapsible';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '../Components/ui/dropdown-menu';
import { Input } from '../Components/ui/input';
import LiveDateTime from './LiveDateTime';
import ProfileAvatar from './ProfileAvatar';
import SessionTimeoutIndicator from './SessionTimeoutIndicator';
import SectionTabs from './SectionTabs';
import ThemeToggle, { applyAppearancePreferences, applyConfiguredTheme } from './ThemeToggle';
import { navigationSearchContext } from '../lib/navigationSearch';

const navItem = (href, label, icon, options = {}) => ({ href, label, icon, permission: permissionForHref(href), ...options });

function permissionForHref(href) {
    if (href === '/dashboard') return 'dashboard.view';
    if (href === '/pegawai') return 'employees.view';
    if (href === '/kepegawaian/dashboard') return 'employees.view';
    if (href === '/pegawai/create' || href === '/pegawai/import') return 'employees.manage';
    if (href === '/pengangkatan') return 'appointments.view';
    if (href === '/mutasi') return 'mutations.view';
    if (href === '/pendidikan') return 'education.view';
    if (href === '/jabatan') return 'positions.view';
    if (href === '/diklat' || href === '/diklat/dashboard') return 'training.view';
    if (href === '/biaya-pendidikan') return 'training_costs.view';
    if (href === '/sertifikasi') return 'certifications.view';
    if (href === '/pelanggaran') return 'violations.view';
    if (href === '/laporan/nominatif') return 'reports.nominative';
    if (href === '/laporan/keadaan') return 'reports.condition';
    if (href === '/laporan/formasi') return 'reports.formation';
    if (href === '/laporan/rekap-diklat') return 'reports.training';
    if (href === '/laporan/rekap-biaya-pendidikan') return 'reports.education';
    if (href === '/payroll') return 'payroll.view';
    if (href === '/payroll/edit') return 'payroll.view';
    if (href === '/payroll/approvals') return 'payroll.approval.manage';
    if (href === '/payroll/publications') return 'payroll.view';
    // FilesController scopes personal slips to the employee in the session;
    // payroll.view only enables its existing administrative view.
    if (href === '/files') return 'profile.view';
    if (href === '/files/data-diri') return 'profile.view';
    if (href === '/profile/data-diri') return 'profile.view';
    if (href === '/profile/slip-gaji') return 'profile.view';
    if (href === '/users') return 'users.view';
    if (href === '/users/access') return 'users.manage';
    if (href === '/audit-log') return 'audit.view';
    if (href === '/config/aplikasi') return 'config.manage';
    if (href === '/config/kuota-jabatan') return 'positions.quota.manage';
    if (href === '/otorisasi') return 'authorization.view';
    if (href === '/pengajuan') return 'authorization.history';
    if (href === '/profile') return 'profile.view';
    if (href.startsWith('/keluarga/')) return 'family.view';

    return undefined;
}

function filterNavigation(items, permissions, role = '') {
    const normalizedRole = String(role || '').toLowerCase();

    return items.reduce((filtered, item) => {
        if (item.roles && !item.roles.map((allowedRole) => String(allowedRole).toLowerCase()).includes(normalizedRole)) {
            return filtered;
        }

        const children = item.items ? filterNavigation(item.items, permissions, normalizedRole) : null;
        if (item.items && children.length === 0) {
            return filtered;
        }
        const resolvedHref = item.hrefOptions?.find((href) => {
            const permission = permissionForHref(href);

            return !permission || permissions.includes(permission);
        }) || item.href;
        const hasPermission = Array.isArray(item.permission)
            ? item.permission.some((permission) => permissions.includes(permission))
            : permissions.includes(item.permission);
        if (!item.items && item.permission && !hasPermission) {
            return filtered;
        }

        filtered.push({ ...item, ...(resolvedHref ? { href: resolvedHref } : {}), ...(item.items ? { items: children } : {}) });

        return filtered;
    }, []);
}

const sectionTabGroups = [
    {
        ariaLabel: 'Status data pegawai',
        matches: ['/pegawai', '/mutasi'],
        items: [
            { href: '/pegawai?tab=active', label: 'Aktif', activePaths: ['/pegawai'], activeWhen: (url) => (new URLSearchParams(String(url || '').split('?')[1] || '').get('tab') || 'active') === 'active', permission: 'employees.view' },
            { href: '/pegawai?tab=nonjob', label: 'Belum Ada Jabatan', activePaths: ['/pegawai'], activeWhen: (url) => new URLSearchParams(String(url || '').split('?')[1] || '').get('tab') === 'nonjob', permission: 'employees.view' },
            { href: '/mutasi', label: 'Purna & Penonaktifan', activePaths: ['/mutasi'], permission: ['employees.view', 'mutations.view'] },
        ],
    },
    {
        ariaLabel: 'Data keluarga',
        matches: ['/keluarga'],
        items: [
            { href: '/keluarga/anak', label: 'Data Anak', preserveQuery: ['uid'], permission: 'family.view' },
            { href: '/keluarga/suami-istri', label: 'Suami/Istri', preserveQuery: ['uid'], permission: 'family.view' },
            { href: '/keluarga/orang-tua', label: 'Orang Tua', preserveQuery: ['uid'], permission: 'family.view' },
        ],
    },
    {
        ariaLabel: 'Status dan karier pegawai',
        matches: ['/pengangkatan'],
        items: [
            { href: '/pengangkatan', label: 'Pengangkatan', permission: 'appointments.view' },
        ],
    },
    {
        ariaLabel: 'Pengembangan kompetensi',
        matches: ['/diklat', '/biaya-pendidikan', '/sertifikasi'],
        items: [
            { href: '/diklat/dashboard', label: 'Dashboard Diklat', permission: 'training.view' },
            { href: '/biaya-pendidikan', label: 'Kegiatan Diklat', permission: 'training_costs.view' },
            { href: '/diklat', label: 'Pelatihan', permission: 'training.view', excludePaths: ['/diklat/dashboard'] },
            { href: '/sertifikasi', label: 'Sertifikasi', permission: 'certifications.view' },
        ],
    },
    {
        ariaLabel: 'Laporan kepegawaian',
        matches: ['/laporan/nominatif', '/laporan/keadaan', '/laporan/formasi'],
        items: [
            { href: '/laporan/nominatif', label: 'Laporan Kepegawaian', permission: 'reports.nominative' },
            { href: '/laporan/keadaan', label: 'Keadaan Pegawai', permission: 'reports.condition' },
            { href: '/laporan/formasi', label: 'Formasi Jabatan', permission: 'reports.formation' },
        ],
    },
    {
        ariaLabel: 'Laporan diklat',
        matches: ['/laporan/rekap-diklat', '/laporan/rekap-biaya-pendidikan'],
        items: [
            { href: '/laporan/rekap-biaya-pendidikan', label: 'Daftar Diklat', permission: 'reports.education' },
            { href: '/laporan/rekap-diklat', label: 'Pelatihan Pegawai', permission: 'reports.training' },
        ],
    },
    {
        ariaLabel: 'Manajemen payroll',
        matches: ['/payroll'],
        items: [
            {
                href: '/payroll',
                label: 'Payroll',
                permission: 'payroll.view',
                activePaths: ['/payroll'],
                activeWhen: (url) => {
                    const path = String(url || '').split('?')[0].replace(/\/$/, '') || '/';

                    return path === '/payroll' || path === '/payroll/edit/create';
                },
            },
            { href: '/payroll/edit', label: 'Edit Payroll', permission: 'payroll.view', excludePaths: ['/payroll/edit/create'] },
            { href: '/payroll/approvals', label: 'Approval Payroll', permission: 'payroll.approval.manage' },
            { href: '/payroll/publications', label: 'Publikasi Slip', permission: 'payroll.view' },
        ],
    },
    {
        ariaLabel: 'Dokumen pegawai',
        matches: ['/files'],
        items: [
            { href: '/files', label: 'Slip Gaji', permission: 'profile.view', activePaths: ['/files'], excludePaths: ['/files/data-diri'] },
            { href: '/files/data-diri', label: 'Data Diri', permission: 'profile.view' },
        ],
    },
    {
        ariaLabel: 'Manajemen user',
        matches: ['/users'],
        items: [
            { href: '/users', label: 'Daftar User', permission: 'users.view', activePaths: ['/users'], excludePaths: ['/users/access'] },
            { href: '/users/access', label: 'Matriks Akses', permission: 'users.manage' },
        ],
    },
    {
        ariaLabel: 'Profil saya',
        matches: ['/profile', '/pengajuan'],
        items: [
            { href: '/profile', label: 'Biodata Saya', permission: 'profile.view', activePaths: ['/profile'], excludePaths: ['/profile/data-diri', '/profile/slip-gaji'] },
            { href: '/profile/data-diri', label: 'Data Diri Saya', permission: 'profile.view', roles: ['admin', 'superadmin', 'kepala'] },
            { href: '/pengajuan', label: 'Riwayat Pengajuan', permission: 'authorization.history' },
            { href: '/profile/slip-gaji', label: 'Slip Gaji Saya', permission: 'profile.view', roles: ['admin', 'superadmin', 'kepala'] },
        ],
    },
];

function sectionTabsForPath(url, permissions, role) {
    const path = String(url || '').split('?')[0].replace(/\/$/, '') || '/';
    const group = sectionTabGroups.find((candidate) => candidate.matches.some((prefix) => path === prefix || path.startsWith(`${prefix}/`)));

    if (!group) return null;

    const visibleItems = group.items.filter((item) => {
        const roleAllowed = !item.roles || item.roles.includes(String(role || '').toLowerCase());
        const hasPermission = Array.isArray(item.permission)
            ? item.permission.some((permission) => permissions.includes(permission))
            : !item.permission || permissions.includes(item.permission);

        return roleAllowed && hasPermission;
    });

    const employeeDetailPath = /^\/pegawai\/[^/]+$/.test(path) && !['/pegawai/import', '/pegawai/create'].includes(path);

    if (group.ariaLabel === 'Status data pegawai' && employeeDetailPath) {
        const currentItem = visibleItems.find((item) => item.activeWhen?.(url)) || visibleItems[0];

        return currentItem ? { ...group, items: [currentItem] } : null;
    }

    return visibleItems.length > 1 ? { ...group, items: visibleItems } : null;
}

const navigationCatalog = [
    navItem('/dashboard', 'Dashboard', LayoutDashboard),
    navItem('/kepegawaian/dashboard', 'Dashboard Kepegawaian', LayoutDashboard, { permission: 'employees.view' }),
    {
        label: 'Kepegawaian',
        icon: UsersRound,
        items: [
            navItem('/pegawai', 'Data Pegawai', UsersRound, {
                permission: ['employees.view', 'mutations.view'],
                hrefOptions: ['/pegawai', '/mutasi'],
                activePrefixes: ['/pegawai/', '/mutasi'],
                matchDescendants: true,
            }),
            navItem('/pengangkatan', 'Status & Karier Pegawai', BriefcaseBusiness, {
                permission: 'appointments.view',
                activePrefixes: ['/pengangkatan'],
                matchDescendants: true,
            }),
            // Satu pintu untuk seluruh data keluarga. Tab Anak, Suami/Istri,
            // dan Orang Tua tetap tersedia di dalam halaman Keluarga.
            navItem('/keluarga/anak', 'Keluarga', UsersRound, { activePrefixes: ['/keluarga/'], matchDescendants: true }),
            navItem('/jabatan', 'Jabatan', BriefcaseBusiness),
            navItem('/pendidikan', 'Pendidikan', GraduationCap),
            navItem('/pelanggaran', 'Pelanggaran', ShieldAlert),
        ],
    },
    {
        label: 'Diklat',
        icon: GraduationCap,
        items: [
            navItem('/diklat/dashboard', 'Dashboard Diklat', GraduationCap, { permission: 'training.view' }),
            navItem('/biaya-pendidikan', 'Kompetensi', GraduationCap, {
                permission: ['training.view', 'training_costs.view', 'certifications.view'],
                hrefOptions: ['/biaya-pendidikan', '/diklat', '/sertifikasi'],
                activePrefixes: ['/diklat', '/biaya-pendidikan', '/sertifikasi'],
                excludeDescendants: ['/diklat/dashboard'],
                matchDescendants: true,
            }),
            navItem('/laporan/rekap-biaya-pendidikan', 'Laporan Diklat', FileBarChart2, {
                permission: ['reports.training', 'reports.education'],
                hrefOptions: ['/laporan/rekap-biaya-pendidikan', '/laporan/rekap-diklat'],
                activePrefixes: ['/laporan/rekap-diklat', '/laporan/rekap-biaya-pendidikan'],
                matchDescendants: true,
            }),
        ],
    },
    navItem('/laporan/nominatif', 'Laporan', FileBarChart2, {
        permission: ['reports.nominative', 'reports.condition', 'reports.formation'],
        hrefOptions: ['/laporan/nominatif', '/laporan/keadaan', '/laporan/formasi'],
        activePrefixes: ['/laporan/nominatif', '/laporan/keadaan', '/laporan/formasi'],
        matchDescendants: true,
    }),
    navItem('/payroll', 'Payroll', Banknote, {
        permission: ['payroll.view', 'payroll.approval.manage'],
        hrefOptions: ['/payroll', '/payroll/edit', '/payroll/approvals', '/payroll/publications'],
        activePrefixes: ['/payroll'],
        matchDescendants: true,
    }),
    navItem('/files', 'Files', FileText, {
        permission: ['payroll.view', 'profile.view'],
        hrefOptions: ['/files', '/files/data-diri'],
        activePrefixes: ['/files'],
        matchDescendants: true,
    }),
    {
        label: 'Administrasi',
        icon: Settings2,
        items: [
            navItem('/otorisasi', 'Approval Pengajuan', ClipboardCheck),
            navItem('/users', 'Data User', UserRound, {
                permission: ['users.view', 'users.manage'],
                hrefOptions: ['/users', '/users/access'],
                activePrefixes: ['/users'],
                matchDescendants: true,
            }),
            navItem('/config/kuota-jabatan', 'Kuota Jabatan', SlidersHorizontal),
            navItem('/audit-log', 'Audit Log', ClipboardList),
        ],
    },
    // Tampilan & tema is a standalone destination so appearance controls
    // are discoverable without expanding the administration group.
    navItem('/config/aplikasi', 'Tampilan & Tema', Palette),
    navItem('/profile', 'Profil Saya', UserRound, {
        permission: ['profile.view', 'authorization.history'],
        hrefOptions: ['/profile', '/pengajuan'],
        activePrefixes: ['/profile', '/pengajuan'],
        matchDescendants: true,
    }),
];

function routeIsActive(url, href, allowDescendantMatch = false, excludeDescendants = [], activePrefixes = []) {
    const path = (url || '').split('?')[0];

    if (path === href) return true;
    if (excludeDescendants.some((excludedPath) => path === excludedPath || path.startsWith(`${excludedPath}/`))) return false;
    if (activePrefixes.some((prefix) => path === prefix || path.startsWith(prefix))) return true;
    if (!allowDescendantMatch || !path.startsWith(`${href}/`)) return false;

    return !excludeDescendants.some((excludedPath) => path === excludedPath || path.startsWith(`${excludedPath}/`));
}

function navigationItemIsActive(item, url, allowDescendantMatch = false) {
    return item.items
        ? item.items.some((child) => navigationItemIsActive(child, url, true))
        : routeIsActive(url, item.href, allowDescendantMatch || item.matchDescendants === true, item.excludeDescendants || [], item.activePrefixes || []);
}

function firstNavigationHref(item) {
    return item.items ? firstNavigationHref(item.items[0]) : item.href;
}

function NavigationEntry({ item, url, onNavigate, onExpandSidebar, depth = 0, sidebarCollapsed = false }) {
    const active = navigationItemIsActive(item, url);
    const Icon = item.icon || ChevronRight;

    if (item.items) {
        return <NavigationGroup item={item} url={url} onNavigate={onNavigate} onExpandSidebar={onExpandSidebar} depth={depth} sidebarCollapsed={sidebarCollapsed} />;
    }

    return (
        <Link
            href={item.href}
            onClick={onNavigate}
            title={sidebarCollapsed ? item.label : undefined}
            className={`simpeg-sidebar-nav-link group inline-flex min-h-11 w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium transition focus:outline-none focus:ring-2 focus:ring-[#FAD873]/70 ${depth > 0 ? 'text-[0.8125rem]' : ''} ${active ? 'simpeg-nav-active shadow-sm' : 'simpeg-nav-link'}`}
        >
            <Icon className={`h-[1.05rem] w-[1.05rem] shrink-0 ${active ? 'simpeg-nav-active-icon' : 'simpeg-nav-icon'}`} strokeWidth={1.8} aria-hidden="true" />
            <span className="simpeg-sidebar-nav-label min-w-0 flex-1 truncate">{item.label}</span>
            {active && <span className="simpeg-sidebar-active-indicator h-1.5 w-1.5 shrink-0 rounded-full bg-[#FAD873]" aria-hidden="true" />}
        </Link>
    );
}

function NavigationGroup({ item, url, onNavigate, onExpandSidebar, depth, sidebarCollapsed = false }) {
    const active = navigationItemIsActive(item, url);
    const [open, setOpen] = useState(() => !sidebarCollapsed && active);
    const Icon = item.icon || ChevronRight;

    useEffect(() => {
        setOpen(!sidebarCollapsed && active);
    }, [active, sidebarCollapsed]);

    return (
        <Collapsible open={open} onOpenChange={setOpen} className={`simpeg-sidebar-nav-group w-full ${depth > 0 ? 'pl-2' : ''}`}>
            <CollapsibleTrigger asChild>
                <button
                    type="button"
                    onClick={(event) => {
                        if (sidebarCollapsed) {
                            event.preventDefault();
                            onExpandSidebar?.();
                        }
                    }}
                    title={sidebarCollapsed ? item.label : undefined}
                    className={`simpeg-sidebar-group-trigger group inline-flex min-h-11 w-full items-center justify-between gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium transition focus:outline-none focus:ring-2 focus:ring-[#FAD873]/70 ${active ? 'simpeg-nav-group-active' : 'simpeg-nav-group-link'}`}
                >
                    <span className="flex min-w-0 items-center gap-3">
                        <Icon className={`h-[1.05rem] w-[1.05rem] shrink-0 ${active ? 'simpeg-nav-group-active-icon' : 'simpeg-nav-icon'}`} strokeWidth={1.8} aria-hidden="true" />
                        <span className="simpeg-sidebar-group-label truncate">{item.label}</span>
                    </span>
                    <ChevronDown className={`simpeg-sidebar-group-chevron h-4 w-4 shrink-0 transition-transform ${active ? 'simpeg-nav-group-active-icon' : 'simpeg-nav-icon'} ${open ? 'rotate-180' : ''}`} strokeWidth={1.8} aria-hidden="true" />
                </button>
            </CollapsibleTrigger>
            <CollapsibleContent className="simpeg-sidebar-nav-content mt-1 flex flex-col gap-1 border-l border-slate-200 pl-3 dark:border-slate-700">
                {item.items.map((child) => <NavigationEntry key={child.href || child.label} item={child} url={url} onNavigate={onNavigate} onExpandSidebar={onExpandSidebar} depth={depth + 1} sidebarCollapsed={sidebarCollapsed} />)}
            </CollapsibleContent>
        </Collapsible>
    );
}

export default function LegacyPageShell({ title, children }) {
    const page = usePage();
    const { appConfig, auth, notificationSummary, sessionTimeoutSeconds, sessionExpiresAt } = page.props;
    const { url } = page;
    const [mobileNavOpen, setMobileNavOpen] = useState(false);
    const [sidebarCollapsed, setSidebarCollapsed] = useState(() => {
        if (typeof window === 'undefined') {
            return false;
        }

        try {
            return window.localStorage.getItem('simpeg-sidebar-collapsed') === '1';
        } catch {
            return false;
        }
    });
    const [sidebarHoverExpanded, setSidebarHoverExpanded] = useState(false);
    const [profileOpen, setProfileOpen] = useState(false);
    const [searchOpen, setSearchOpen] = useState(false);
    const [notificationsOpen, setNotificationsOpen] = useState(false);
    const [globalSearch, setGlobalSearch] = useState(page.props.filters?.search || '');
    const searchContext = navigationSearchContext(url, page.props.filters, title);
    useEffect(() => {
        setGlobalSearch(page.props.filters?.search || '');
        setSearchOpen(false);
    }, [url, page.props.filters?.search]);
    const [isDarkTheme, setIsDarkTheme] = useState(() => typeof document !== 'undefined' && document.documentElement.classList.contains('dark'));

    useEffect(() => {
        if (typeof document === 'undefined') {
            return undefined;
        }

        const syncTheme = () => setIsDarkTheme(document.documentElement.classList.contains('dark'));
        const observer = new MutationObserver(syncTheme);
        observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
        syncTheme();

        return () => observer.disconnect();
    }, []);
    const user = auth?.user ?? {};
    const permissions = user.permissions || [];
    const canSearchEmployees = permissions.includes('employees.view');
    const canSearchPage = searchContext.contextual || canSearchEmployees;
    const canViewNotifications = permissions.includes('notifications.view');
    const canViewOwnPayslip = permissions.includes('profile.view') && Boolean(user.id_pegawai) && user.hak_akses !== 'user';
    const unreadCount = Number(notificationSummary?.unread_count || 0);
    const latestNotifications = Array.isArray(notificationSummary?.latest) ? notificationSummary.latest : [];
    const homeHref = permissions.includes('dashboard.view')
        ? '/dashboard'
        : '/profile';
    const navigation = filterNavigation(navigationCatalog, permissions, user.hak_akses);
    const mobileNavigation = navigation.slice(0, 4);
    const [mobilePendingIndex, setMobilePendingIndex] = useState(null);
    useEffect(() => setMobilePendingIndex(null), [url]);
    const mobileRouteIndex = mobileNavigation.findIndex((item) => navigationItemIsActive(item, url));
    const mobileActiveIndex = mobileNavOpen ? mobileNavigation.length : mobilePendingIndex ?? (mobileRouteIndex < 0 ? mobileNavigation.length : mobileRouteIndex);
    const sectionTabs = useMemo(() => sectionTabsForPath(url, permissions, user.hak_akses), [url, permissions, user.hak_akses]);
    const displayName = user.nama_user || 'Pengguna SIMPEG';
    const roleLabel = user.role_label || user.hak_akses || 'Pengguna';
    const appName = appConfig?.name || 'SIMPEG';
    const websiteUrl = appConfig?.websiteUrl || '';
    const footerText = appConfig?.footerText || `${appName} · Sistem Kepegawaian`;
    const appLogoUrl = appConfig?.sidebarLogoUrl || appConfig?.logoUrl || '/images/bkk-simpeg-blue-logo.png';
    const darkAppLogoUrl = appConfig?.sidebarDarkLogoUrl || appConfig?.darkLogoUrl || '/images/bkk-simpeg-dark-logo.png';
    const sidebarColor = ['theme', 'ink', 'navy', 'light'].includes(appConfig?.sidebarColor)
        ? appConfig.sidebarColor
        : 'theme';
    const fontSize = ['compact', 'normal', 'large'].includes(appConfig?.fontSize)
        ? appConfig.fontSize
        : 'normal';
    const density = ['compact', 'comfortable', 'spacious'].includes(appConfig?.density)
        ? appConfig.density
        : 'comfortable';
    const profileHref = '/profile';
    const profileLabel = 'Profil Saya';
    const pageLabel = useMemo(() => title || 'SIMPEG', [title]);
    const handleNavigation = () => setMobileNavOpen(false);
    const sidebarIsCollapsed = sidebarCollapsed && !sidebarHoverExpanded;
    const expandSidebar = () => {
        setSidebarHoverExpanded(false);
        setSidebarCollapsed(false);
    };

    function toggleSidebar() {
        setSidebarHoverExpanded(false);
        setSidebarCollapsed((collapsed) => !collapsed);
    }

    function handleSidebarMouseEnter() {
        if (sidebarCollapsed && typeof window !== 'undefined' && window.matchMedia('(min-width: 1024px)').matches) {
            setSidebarHoverExpanded(true);
        }
    }

    function handleSidebarMouseLeave() {
        if (sidebarCollapsed) {
            setSidebarHoverExpanded(false);
        }
    }

    useEffect(() => {
        try {
            window.localStorage.setItem('simpeg-sidebar-collapsed', sidebarCollapsed ? '1' : '0');
        } catch {
            // The collapse control still works for the current page when storage is unavailable.
        }
    }, [sidebarCollapsed]);

    useEffect(() => {
        if (typeof document === 'undefined') {
            return;
        }

        if (fontSize === 'normal') {
            delete document.documentElement.dataset.simpegFontSize;
        } else {
            document.documentElement.dataset.simpegFontSize = fontSize;
        }
    }, [fontSize]);

    useEffect(() => {
        if (typeof document === 'undefined') {
            return;
        }

        document.documentElement.dataset.simpegDensity = density;
    }, [density]);

    useEffect(() => {
        applyConfiguredTheme(appConfig, { isLogin: false });
        applyAppearancePreferences(appConfig);
    }, [appConfig?.allowUserTheme, appConfig?.defaultTheme, appConfig?.reduceMotion]);

    useEffect(() => {
        if (!mobileNavOpen && !profileOpen && !searchOpen && !notificationsOpen) {
            return undefined;
        }

        function closeMenus(event) {
            if (event.key === 'Escape') {
                setMobileNavOpen(false);
                setProfileOpen(false);
                setSearchOpen(false);
                setNotificationsOpen(false);
            }
        }

        document.addEventListener('keydown', closeMenus);

        return () => document.removeEventListener('keydown', closeMenus);
    }, [mobileNavOpen, profileOpen, searchOpen, notificationsOpen]);

    useEffect(() => {
        if (!notificationsOpen) {
            return undefined;
        }

        function closeOnOutsideClick(event) {
            if (!event.target.closest('[data-notification-popover]')) {
                setNotificationsOpen(false);
            }
        }

        document.addEventListener('pointerdown', closeOnOutsideClick);

        return () => document.removeEventListener('pointerdown', closeOnOutsideClick);
    }, [notificationsOpen]);

    useEffect(() => {
        if (!searchOpen) {
            return undefined;
        }

        function closeSearchOnOutsideClick(event) {
            if (!event.target.closest('.simpeg-search-dialog')) {
                setSearchOpen(false);
            }
        }

        document.addEventListener('pointerdown', closeSearchOnOutsideClick);

        return () => document.removeEventListener('pointerdown', closeSearchOnOutsideClick);
    }, [searchOpen]);

    function toggleNotifications() {
        const nextOpen = !notificationsOpen;
        setProfileOpen(false);
        setNotificationsOpen(nextOpen);

        if (nextOpen && unreadCount > 0) {
            router.post('/notifikasi/read', {}, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            });
        }
    }

    function submitGlobalSearch(event) {
        event.preventDefault();
        if (!canSearchPage) {
            return;
        }

        const query = globalSearch.trim();

        setSearchOpen(false);
        router.get(searchContext.target, { ...searchContext.params, search: query }, { preserveState: false, preserveScroll: true });
    }

    const sidebar = (
        <aside id="primary-navigation" data-sidebar-color={sidebarColor} onMouseEnter={handleSidebarMouseEnter} onMouseLeave={handleSidebarMouseLeave} className={`simpeg-sidebar fixed inset-y-0 left-0 z-50 flex h-dvh w-[18rem] flex-col overflow-hidden border-r shadow-xl transition-[width,transform] duration-300 lg:sticky lg:top-0 lg:inset-x-auto lg:bottom-auto lg:z-auto lg:h-dvh lg:min-h-0 lg:w-[17rem] lg:self-start lg:translate-x-0 lg:shadow-none ${sidebarIsCollapsed ? 'simpeg-sidebar-collapsed' : ''} ${sidebarHoverExpanded ? 'simpeg-sidebar-hover-expanded' : ''} ${mobileNavOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'}`}>
            <div className="simpeg-sidebar-inner flex min-h-0 flex-1 flex-col p-4 sm:p-5">
                <div className="simpeg-sidebar-brand relative flex items-center justify-between gap-2">
                    <Link href={homeHref} onClick={() => setMobileNavOpen(false)} aria-label={`Buka beranda ${appName}`} className="simpeg-sidebar-brand-link simpeg-sidebar-brand-link--logo-only flex shrink-0 items-center text-left focus:outline-none focus:ring-2 focus:ring-[#FAD873]/70">
                        <span className="simpeg-sidebar-logo flex shrink-0 items-center justify-center overflow-hidden">
                            <img src={isDarkTheme ? darkAppLogoUrl : appLogoUrl} alt={`Logo ${appName}`} width="310" height="126" decoding="async" className="simpeg-sidebar-logo-image h-full w-full object-contain" />
                        </span>
                    </Link>
                    <button type="button" className="simpeg-utility absolute right-0 top-0 inline-flex min-h-11 min-w-11 items-center justify-center rounded-xl border lg:hidden" onClick={() => setMobileNavOpen(false)} aria-label="Tutup navigasi">
                        <X className="h-5 w-5" strokeWidth={1.8} aria-hidden="true" />
                    </button>
                </div>
                <nav className="simpeg-sidebar-history-nav" aria-label="Navigasi halaman">
                    <button type="button" className="simpeg-sidebar-history-button" onClick={() => window.history.back()} aria-label="Kembali ke halaman sebelumnya" title="Kembali">
                        <ArrowLeft className="h-[1.1rem] w-[1.1rem]" strokeWidth={1.8} aria-hidden="true" />
                    </button>
                    <button type="button" className="simpeg-sidebar-history-button" onClick={() => window.history.forward()} aria-label="Maju ke halaman berikutnya" title="Maju">
                        <ArrowRight className="h-[1.1rem] w-[1.1rem]" strokeWidth={1.8} aria-hidden="true" />
                    </button>
                    <button type="button" className="simpeg-sidebar-history-button" onClick={() => window.location.reload()} aria-label="Muat ulang halaman" title="Muat ulang">
                        <RefreshCw className="h-[1.1rem] w-[1.1rem]" strokeWidth={1.8} aria-hidden="true" />
                    </button>
                </nav>
                <div className="simpeg-sidebar-nav-scroll mt-8 min-h-0 flex-1 overflow-y-auto overscroll-contain pr-1">
                    <p className="simpeg-sidebar-section-label simpeg-muted mb-3 px-3 text-xs font-medium">Menu utama</p>
                    <nav className="simpeg-sidebar-nav flex flex-col gap-1.5" aria-label="Navigasi utama">
                        {navigation.map((item) => <NavigationEntry key={item.href || item.label} item={item} url={url} onNavigate={handleNavigation} onExpandSidebar={expandSidebar} sidebarCollapsed={sidebarIsCollapsed} />)}
                    </nav>
                </div>

                <div className="mt-auto shrink-0 pt-3">
                    <div className="simpeg-sidebar-profile mb-3 flex items-center gap-3 rounded-2xl bg-slate-100 p-3 dark:bg-slate-800">
                        <span className="flex h-10 w-10 shrink-0 overflow-hidden rounded-full bg-slate-900 text-xs font-medium text-[#FAD873] dark:bg-slate-700">
                            <ProfileAvatar gender={user.jk} photoUrl={user.foto_url} alt={`Avatar ${displayName}`} />
                        </span>
                        <div className="simpeg-sidebar-profile-details min-w-0">
                            <p className="simpeg-text truncate text-sm font-medium">{displayName}</p>
                            <p className="simpeg-muted truncate text-xs">{roleLabel}</p>
                        </div>
                    </div>
                    <Link href="/logout" method="post" as="button" className="simpeg-sidebar-logout inline-flex min-h-11 w-full items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition focus:outline-none focus:ring-2 focus:ring-[#FAD873]/70">
                        <LogOut className="h-[1.05rem] w-[1.05rem]" strokeWidth={1.8} aria-hidden="true" />
                        <span className="simpeg-sidebar-logout-label">Keluar</span>
                    </Link>
                </div>
            </div>
        </aside>
    );

    return (
        <>
            <Head title={title} />
            <div className={`simpeg-app-canvas min-h-dvh ${isDarkTheme ? 'simpeg-theme-dark' : ''} ${url === '/dashboard' || url.startsWith('/dashboard?') ? 'simpeg-route-dashboard' : ''} ${searchOpen ? 'simpeg-search-active' : ''}`}>
                <div className="simpeg-shell-frame flex min-h-dvh w-full overflow-x-clip">
                    {sidebar}
                    {mobileNavOpen && <button type="button" className="simpeg-mobile-nav-overlay fixed inset-0 z-40 lg:hidden" onClick={() => setMobileNavOpen(false)} aria-label="Tutup menu" />}

                    <div className="simpeg-shell-content min-w-0 flex-1">
                    <header className={`simpeg-header sticky top-0 z-30 border-b backdrop-blur-xl ${notificationsOpen || profileOpen ? 'simpeg-header-popover-open' : ''}`}>
                        <div className="simpeg-header-inner mx-auto flex min-h-[4.75rem] min-w-0 max-w-[1600px] items-center gap-3 px-3 sm:px-6 lg:px-8">
                            <div className="simpeg-mobile-page-context hidden min-w-0">
                                <p className="simpeg-muted text-xs">SIMPEG</p>
                                <p className="simpeg-text truncate text-sm font-semibold">{pageLabel}</p>
                            </div>
                            <Button type="button" variant="outline" size="icon" className="simpeg-mobile-header-menu simpeg-utility shrink-0 lg:hidden" onClick={() => setMobileNavOpen(true)} aria-expanded={mobileNavOpen} aria-controls="primary-navigation" aria-label="Buka navigasi">
                                <Menu className="h-5 w-5" strokeWidth={1.8} aria-hidden="true" />
                            </Button>
                            <button type="button" className="simpeg-header-sidebar-toggle hidden shrink-0 lg:inline-flex" onClick={toggleSidebar} aria-label={sidebarIsCollapsed ? 'Tampilkan label navigasi' : 'Sembunyikan sidebar'} aria-expanded={!sidebarIsCollapsed} aria-controls="primary-navigation" title={sidebarIsCollapsed ? 'Tampilkan label navigasi' : 'Sembunyikan sidebar'}>
                                {sidebarIsCollapsed ? <PanelLeftOpen className="h-5 w-5" strokeWidth={1.8} aria-hidden="true" /> : <PanelLeftClose className="h-5 w-5" strokeWidth={1.8} aria-hidden="true" />}
                            </button>
                            <div className="simpeg-header-context hidden min-w-0 shrink-0 sm:block">
                                <p className="simpeg-muted text-xs font-medium">SIMPEG / {roleLabel}</p>
                                <p className="simpeg-text truncate text-base font-medium">{pageLabel}</p>
                            </div>

                            <LiveDateTime />

                            {canSearchPage && <button type="button" className="simpeg-search-trigger min-w-0 max-w-xl flex-1" onClick={() => { setProfileOpen(false); setNotificationsOpen(false); setSearchOpen(true); }} aria-label={`Buka pencarian ${searchContext.label}`}>
                                <Search className="h-4 w-4 shrink-0" strokeWidth={1.8} aria-hidden="true" />
                                <span className={`min-w-0 flex-1 truncate text-left ${globalSearch ? '' : 'simpeg-search-placeholder'}`}>{globalSearch || searchContext.placeholder}</span>
                            </button>}

                            <div className="simpeg-header-actions ml-auto flex shrink-0 items-center gap-2 sm:gap-3">
                            <SessionTimeoutIndicator timeoutSeconds={sessionTimeoutSeconds} expiresAt={sessionExpiresAt} />
                            <ThemeToggle defaultTheme={appConfig?.defaultTheme} allowUserTheme={appConfig?.allowUserTheme !== false} />

                            {canViewNotifications && <div className="relative shrink-0" data-notification-popover>
                                <button
                                    type="button"
                                    className="simpeg-utility relative inline-flex min-h-11 min-w-11 items-center justify-center rounded-xl border shadow-sm focus:outline-none focus:ring-2 focus:ring-[var(--simpeg-primary-border)]"
                                    onClick={toggleNotifications}
                                    aria-label={unreadCount > 0 ? `Notifikasi, ${unreadCount} belum dibaca` : 'Notifikasi'}
                                    aria-expanded={notificationsOpen}
                                    aria-haspopup="dialog"
                                >
                                    <Bell className="h-5 w-5" strokeWidth={1.8} aria-hidden="true" />
                                    {unreadCount > 0 && <span className="simpeg-notification-badge" aria-hidden="true">{unreadCount > 9 ? '9+' : unreadCount}</span>}
                                </button>

                                {notificationsOpen && <div className="simpeg-notification-popover fixed inset-x-3 top-[calc(4.75rem+0.6rem)] z-50 w-auto overflow-hidden rounded-2xl border shadow-2xl sm:absolute sm:inset-x-auto sm:right-0 sm:top-[calc(100%+0.6rem)] sm:w-[min(24rem,calc(100vw-1.5rem))]" role="dialog" aria-label="Notifikasi terbaru">
                                    <div className="simpeg-border flex items-center justify-between gap-3 border-b px-4 py-3">
                                        <div>
                                            <p className="simpeg-text text-sm font-semibold">Notifikasi</p>
                                            <p className="simpeg-muted mt-0.5 text-xs">Pantau pengajuan dan hasil persetujuan.</p>
                                        </div>
                                        {unreadCount > 0 && <span className="simpeg-notification-count">{unreadCount} belum dibaca</span>}
                                    </div>

                                    {latestNotifications.length > 0 ? <div className="max-h-80 overflow-y-auto p-2">
                                        {latestNotifications.map((notification) => <Link
                                            key={notification.id_notif}
                                            href={notification.read_url || '/notifikasi'}
                                            method={notification.read_url ? "post" : "get"}
                                            as="a"
                                            onClick={() => setNotificationsOpen(false)}
                                            className="simpeg-notification-item block rounded-xl px-3 py-3 transition focus:outline-none focus:ring-2 focus:ring-[var(--simpeg-primary-border)]"
                                        >
                                            <div className="flex items-start justify-between gap-3">
                                                <p className="simpeg-text min-w-0 text-sm font-medium">{notification.judul || 'Pemberitahuan'}</p>
                                                {notification.status_baca === 'unread' && <span className="simpeg-notification-dot" aria-label="Belum dibaca" />}
                                            </div>
                                            <p className="simpeg-muted mt-1 line-clamp-2 text-xs leading-5">{notification.pesan || '-'}</p>
                                            <p className="simpeg-muted mt-2 text-[0.6875rem]">{notification.waktu || '-'}</p>
                                        </Link>)}
                                    </div> : <div className="px-4 py-8 text-center">
                                        <Bell className="simpeg-muted mx-auto h-5 w-5" strokeWidth={1.8} aria-hidden="true" />
                                        <p className="simpeg-text mt-3 text-sm font-medium">Belum ada notifikasi baru.</p>
                                        <p className="simpeg-muted mt-1 text-xs">Status pengajuan akan tampil di sini.</p>
                                    </div>}

                                    <div className="simpeg-border border-t p-2">
                                        <Link href="/notifikasi" onClick={() => setNotificationsOpen(false)} className="simpeg-notification-all inline-flex min-h-10 w-full items-center justify-center rounded-xl px-3 py-2 text-sm font-medium transition focus:outline-none focus:ring-2 focus:ring-[var(--simpeg-primary-border)]">Lihat semua notifikasi</Link>
                                    </div>
                                </div>}
                            </div>}

                            <div className="relative shrink-0">
                                <DropdownMenu open={profileOpen} onOpenChange={setProfileOpen}>
                                    <DropdownMenuTrigger asChild onClick={() => { setNotificationsOpen(false); setSearchOpen(false); }}>
                                            <button type="button" className="simpeg-profile-trigger simpeg-utility inline-flex min-h-11 max-w-[11rem] items-center gap-2 rounded-2xl border px-2.5 shadow-sm focus:outline-none focus:ring-2 focus:ring-[var(--simpeg-focus-ring)] sm:gap-3 sm:px-3">
                                            <span className="flex h-8 w-8 shrink-0 overflow-hidden rounded-full bg-slate-900 text-[0.625rem] font-medium text-[#FAD873] dark:bg-slate-700">
                                                <ProfileAvatar gender={user.jk} photoUrl={user.foto_url} alt={`Avatar ${displayName}`} />
                                            </span>
                                            <span className="hidden min-w-0 text-left sm:block">
                                                <span className="simpeg-text block truncate text-xs font-medium">{displayName}</span>
                                                <span className="simpeg-muted block truncate text-xs">{roleLabel}</span>
                                            </span>
                                            <ChevronDown className={`hidden h-4 w-4 shrink-0 text-slate-400 transition-transform sm:block ${profileOpen ? 'rotate-180' : ''}`} strokeWidth={1.8} aria-hidden="true" />
                                        </button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent className="simpeg-account-menu absolute right-0 top-[calc(100%+0.6rem)] w-60 backdrop-blur-xl">
                                        <div className="simpeg-border border-b px-3 py-2.5">
                                            <p className="simpeg-text truncate text-sm font-medium">{displayName}</p>
                                            <p className="simpeg-muted truncate text-xs">{roleLabel}</p>
                                        </div>
                                        <DropdownMenuItem asChild>
                                            <Link href={profileHref}>
                                                <UserRound className="simpeg-account-menu-icon h-4 w-4" strokeWidth={1.8} aria-hidden="true" />
                                                {profileLabel}
                                            </Link>
                                        </DropdownMenuItem>
                                        {canViewOwnPayslip && <DropdownMenuItem asChild>
                                            <Link href="/profile/slip-gaji">
                                                <FileText className="simpeg-account-menu-icon h-4 w-4" strokeWidth={1.8} aria-hidden="true" />
                                                Slip Gaji Saya
                                            </Link>
                                        </DropdownMenuItem>}
                                        <DropdownMenuItem asChild className="simpeg-account-menu-logout text-rose-700 dark:text-rose-300">
                                            <Link href="/logout" method="post" as="button">
                                                <LogOut className="h-4 w-4" strokeWidth={1.8} aria-hidden="true" />
                                                Keluar
                                            </Link>
                                        </DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </div>
                            </div>
                        </div>
                    </header>

                    <main data-simpeg-export-root className="mx-auto min-w-0 max-w-[1600px] px-3 py-5 sm:px-6 sm:py-7 lg:px-8 lg:py-8">
                        {sectionTabs && <SectionTabs items={sectionTabs.items} ariaLabel={sectionTabs.ariaLabel} />}
                        {children}
                    </main>
                    <footer className="simpeg-shell-footer simpeg-border simpeg-muted mx-auto flex w-full max-w-[1600px] flex-wrap items-center justify-between gap-x-4 gap-y-1 border-t px-3 py-4 text-xs sm:px-6 lg:px-8">
                        <span>{footerText}</span>
                        {websiteUrl && <a href={websiteUrl} target="_blank" rel="noreferrer" className="text-[var(--simpeg-link)] underline-offset-4 hover:underline">Kunjungi website</a>}
                    </footer>
                    </div>
                </div>
            </div>
            <nav className="simpeg-mobile-bottom-nav" aria-label="Navigasi bawah" style={{ '--mobile-active-x': `${((mobileActiveIndex + 0.5) / (mobileNavigation.length + 1)) * 100}%` }}>
                <span className="simpeg-mobile-bottom-nav-indicator" aria-hidden="true" />
                {mobileNavigation.map((item, index) => {
                    const Icon = item.icon || ChevronRight;
                    const active = mobileActiveIndex === index;
                    return <Link key={item.label} href={firstNavigationHref(item)} onClick={() => { setMobilePendingIndex(index); setMobileNavOpen(false); }} className={`simpeg-mobile-bottom-nav-item ${active ? 'is-active' : ''}`} aria-current={!mobileNavOpen && navigationItemIsActive(item, url) ? 'page' : undefined}>
                        <span className="simpeg-mobile-bottom-nav-icon"><Icon size={22} strokeWidth={1.8} aria-hidden="true" /></span>
                        <span className="simpeg-mobile-bottom-nav-label">{item.label === 'Kepegawaian' ? 'Pegawai' : item.label === 'Dashboard' ? 'Beranda' : item.label === 'Dashboard Kepegawaian' ? 'SDM' : item.label}</span>
                    </Link>;
                })}
                <button type="button" className={`simpeg-mobile-bottom-nav-item ${mobileActiveIndex === mobileNavigation.length ? 'is-active' : ''}`} aria-expanded={mobileNavOpen} aria-controls="primary-navigation" onClick={() => { setProfileOpen(false); setNotificationsOpen(false); setMobileNavOpen((open) => !open); }}>
                    <span className="simpeg-mobile-bottom-nav-icon"><Menu size={22} strokeWidth={1.8} aria-hidden="true" /></span>
                    <span className="simpeg-mobile-bottom-nav-label">Menu</span>
                </button>
            </nav>
            {canSearchPage && searchOpen && <div className="simpeg-search-overlay" onClick={(event) => { if (event.target === event.currentTarget) setSearchOpen(false); }}>
                <div className="simpeg-search-dialog" role="dialog" aria-modal="true" aria-labelledby="global-search-title">
                    <p id="global-search-title" className="sr-only">Pencarian {searchContext.label}</p>
                    <form onSubmit={submitGlobalSearch}>
                        <div className="simpeg-search-dialog-input">
                            <Search className="h-5 w-5 shrink-0" strokeWidth={1.8} aria-hidden="true" />
                            <label className="sr-only" htmlFor="global-employee-search">{searchContext.placeholder}</label>
                            <Input unstyled autoFocus spellCheck={false} autoComplete="off" id="global-employee-search" type="search" value={globalSearch} onChange={(event) => setGlobalSearch(event.target.value)} placeholder={searchContext.placeholder} aria-label={searchContext.placeholder} className="simpeg-text min-w-0 flex-1 bg-transparent px-2 text-base outline-none placeholder:text-[var(--simpeg-subtle)]" />
                            <button type="button" className="simpeg-search-close" onClick={() => setSearchOpen(false)} aria-label="Tutup pencarian"><kbd>Esc</kbd></button>
                        </div>
                    </form>
                    <div className="simpeg-search-dialog-footer">
                        <span>Mencari di {searchContext.label} sesuai tab dan filter aktif.</span>
                        <span className="hidden sm:inline">Enter untuk mencari · Esc untuk menutup</span>
                    </div>
                </div>
            </div>}
        </>
    );
}
