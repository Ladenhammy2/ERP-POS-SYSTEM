import React from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import {
    faBell as farBell, faBuilding as farBuilding, faCalendarDays as farCalendarDays,
    faCalendarXmark as farCalendarXmark, faCircleCheck as farCircleCheck,
    faCircleDot as farCircleDot, faCirclePause as farCirclePause,
    faCirclePlay as farCirclePlay, faCircleQuestion as farCircleQuestion,
    faCircleUser as farCircleUser, faCircleXmark as farCircleXmark,
    faClock as farClock, faComment as farComment, faCommentDots as farCommentDots,
    faCopy as farCopy, faEnvelope as farEnvelope, faEnvelopeOpen as farEnvelopeOpen,
    faEye as farEye, faEyeSlash as farEyeSlash, faFile as farFile,
    faFileExcel as farFileExcel, faFileLines as farFileLines, faHeart as farHeart,
    faIdCard as farIdCard, faImage as farImage, faMessage as farMessage,
    faNoteSticky as farNoteSticky, faPaperPlane as farPaperPlane,
    faPenToSquare as farPenToSquare, faStar as farStar, faSun as farSun,
    faMoon as farMoon, faTrashCan as farTrashCan, faUser as farUser,
} from '@fortawesome/free-regular-svg-icons';
import {
    faAlignCenter, faAlignJustify, faAlignLeft, faAlignRight,
    faArrowDown, faArrowLeft, faArrowRight, faArrowRotateLeft,
    faArrowRotateRight, faArrowTrendDown, faArrowTrendUp, faArrowUp,
    faArrowsLeftRight, faArrowsRotate, faAward, faBagShopping,
    faBan, faBarcode, faBars, faBell, faBolt, faBookOpen,
    faBox, faBoxArchive, faBoxOpen, faBoxesStacked, faBriefcase,
    faBuilding, faBullhorn, faBusinessTime, faCalculator, faCalendarDays,
    faCalendarXmark, faCartFlatbed, faCartShopping, faChampagneGlasses,
    faChartColumn, faChartPie, faCheck, faCheckDouble, faChevronDown,
    faChevronLeft, faChevronRight, faChevronUp, faCircleArrowDown,
    faCircleArrowUp, faCircleCheck, faCircleDot, faCircleExclamation,
    faCircleInfo, faCircleMinus, faCirclePause, faCirclePlay,
    faCirclePlus, faCircleQuestion, faCircleUser, faCircleXmark,
    faClipboardList, faClock, faClockRotateLeft, faCloudArrowUp,
    faCloud, faCodeBranch, faCoins, faComment, faCommentDots,
    faCopy, faCreditCard, faCrown, faDatabase, faDeleteLeft, faDesktop,
    faDollarSign, faDownload, faEnvelope, faEnvelopeOpen, faEraser,
    faExpand, faEye, faEyeSlash, faFile, faFileArrowDown,
    faFileCircleCheck, faFileExcel, faFileLines, faFilePen, faFilter,
    faFloppyDisk, faFolderTree, faGaugeHigh, faGear, faGears,
    faGift, faGlobe, faGraduationCap, faGrip, faHandHoldingDollar, faHandshake,
    faHardDrive, faHashtag, faHeading, faHeart, faHeartPulse,
    faHelmetSafety, faHouse, faIdCard, faImage, faInbox,
    faItalic, faKey, faLandmark, faLayerGroup, faLink,
    faLinkSlash, faList, faListCheck, faListOl, faLocationDot,
    faStopwatch, faTextSlash, faToggleOff, faToggleOn,
    faLock, faLockOpen, faMagnifyingGlass, faMagnifyingGlassMinus,
    faMagnifyingGlassPlus, faMessage, faMicrochip, faMinus, faMobileScreen,
    faMoneyBill, faMoon, faMugHot, faNoteSticky, faObjectGroup,
    faPalette, faPaperclip, faPaperPlane, faPause, faPen,
    faPencil, faPenToSquare, faPercent, faPhone, faPlay,
    faPlug, faPlus, faPrint, faQrcode, faQuoteLeft,
    faReceipt, faRepeat, faRightFromBracket, faRightLeft, faRightToBracket,
    faRobot, faRocket, faRotate, faRotateLeft, faRotateRight,
    faRuler, faScaleBalanced, faScroll, faSeedling, faShield,
    faShieldHalved, faSitemap, faSliders, faSpinner, faStar,
    faStore, faStrikethrough, faSun, faTableCells, faTableCellsLarge, faTableColumns,
    faTag, faTags, faTicket, faTrashCan, faTriangleExclamation,
    faTrophy, faTruck, faUnderline, faUpDown, faUpload,
    faUser, faUserCheck, faUserGear, faUserPlus, faUserXmark,
    faUsers, faVideo, faWallet, faWandMagicSparkles, faWater,
    faWrench, faXmark, faBold,
} from '@fortawesome/free-solid-svg-icons';

// Tailwind breakpoints (mobile-first) for resolving responsive size classes.
const TAILWIND_BP = { sm: 640, md: 768, lg: 1024, xl: 1280, '2xl': 1536 };

// size/w/h utility token → px (w-3.5 → 14, size-4 → 16, h-[18px] → 18).
const sizeTokenPx = (tok) => {
    if (tok === 'px') return 1;
    const arb = tok.match(/^\[(\d+(?:\.\d+)?)(px|rem|em)\]$/);
    if (arb) return arb[2] === 'px' ? Number(arb[1]) : Number(arb[1]) * 16;
    const n = Number(tok);
    return Number.isFinite(n) ? n * 4 : null;
};

// Resolve the icon pixel size declared via Tailwind classes for the current
// viewport. Returns { hit, px }: `hit` = a sizing utility was present (even
// when unparseable, e.g. w-full → px null → caller defers to CSS instead of
// forcing the 24px default).
const classSizePx = (className) => {
    const bpPx = {};
    let base = null;
    let hit = false;
    for (const cls of String(className).split(/\s+/)) {
        const m = cls.match(/^(?:(sm|md|lg|xl|2xl):)?(?:size|w|h)-(.+)$/);
        if (!m) continue;
        hit = true;
        const px = sizeTokenPx(m[2]);
        if (px == null) continue;
        if (m[1]) bpPx[m[1]] = px; else base = px;
    }
    if (!hit) return { hit, px: null };
    const vw = typeof window !== 'undefined' ? window.innerWidth : 0;
    let px = base;
    for (const [bp, min] of Object.entries(TAILWIND_BP)) {
        if (vw >= min && bpPx[bp] != null) px = bpPx[bp];
    }
    return { hit, px };
};

/**
 * lucide-react → Font Awesome shim.
 *
 * vite.config.js aliases `lucide-react` to this file, so every existing
 * `import { X } from 'lucide-react'` renders a Font Awesome glyph with the
 * same API surface the app uses: `size` (px), `color`, `className`, `style`,
 * `onClick`, etc. Lucide-only stroke props (`strokeWidth`,
 * `absoluteStrokeWidth`, `fill`) are swallowed — FA icons are filled paths.
 *
 * Sizing: lucide icons are 24×24 squares; FA viewBoxes vary in aspect, so
 * width+height are both pinned to the resolved size and the glyph
 * letterboxes centered (SVG preserveAspectRatio keeps proportions — no
 * distortion). Priority: explicit `size` prop → size utilities found in
 * `className` (w-N, h-N, size-N — responsive variants included) → 24px
 * fallback. An inline style is required because FA's stylesheet would
 * otherwise outrank the classes.
 */
const faIcon = (icon) => {
    const FaBacked = React.forwardRef(function FaBacked(
        { size, color, strokeWidth, absoluteStrokeWidth, fill, className = '', style, ...rest },
        ref
    ) {
        let px;
        if (size != null) {
            px = typeof size === 'number' ? size : (parseFloat(size) || 24);
        } else {
            const c = classSizePx(className);
            px = c.hit ? c.px : 24;
        }
        return (
            <FontAwesomeIcon
                ref={ref}
                icon={icon}
                className={className}
                style={{ ...(px != null ? { width: px, height: px } : {}), ...(color ? { color } : {}), ...style }}
                {...rest}
            />
        );
    });
    return FaBacked;
};

export const Activity = faIcon(faHeartPulse);
export const ActivityIcon = Activity;
export const AlertCircle = faIcon(faCircleExclamation);
export const AlertTriangle = faIcon(faTriangleExclamation);
export const AlignCenter = faIcon(faAlignCenter);
export const AlignJustify = faIcon(faAlignJustify);
export const AlignLeft = faIcon(faAlignLeft);
export const AlignRight = faIcon(faAlignRight);
export const ArrowDown = faIcon(faArrowDown);
export const ArrowDownCircle = faIcon(faCircleArrowDown);
export const ArrowDownToLine = faIcon(faDownload);
export const ArrowLeft = faIcon(faArrowLeft);
export const ArrowLeftRight = faIcon(faArrowsLeftRight);
export const ArrowRight = faIcon(faArrowRight);
export const ArrowRightLeft = faIcon(faRightLeft);
export const ArrowUp = faIcon(faArrowUp);
export const ArrowUpCircle = faIcon(faCircleArrowUp);
export const ArrowUpDown = faIcon(faUpDown);
export const ArrowUpFromLine = faIcon(faUpload);
export const ArrowUpRight = faIcon(faArrowTrendUp);
export const ArrowUpToLine = faIcon(faUpload);
export const Award = faIcon(faAward);
export const BadgeCheck = faIcon(farCircleCheck);
export const Ban = faIcon(faBan);
export const Banknote = faIcon(faMoneyBill);
export const BarChart = faIcon(faChartColumn);
export const BarChart3 = faIcon(faChartColumn);
export const Barcode = faIcon(faBarcode);
export const Bell = faIcon(farBell);
export const Binary = faIcon(faMicrochip);
export const Bold = faIcon(faBold);
export const BookOpen = faIcon(faBookOpen);
export const Bot = faIcon(faRobot);
export const Boxes = faIcon(faBoxesStacked);
export const Briefcase = faIcon(faBriefcase);
export const Building2 = faIcon(farBuilding);
export const Calculator = faIcon(faCalculator);
export const Calendar = faIcon(farCalendarDays);
export const CalendarClock = faIcon(faBusinessTime);
export const CalendarDays = faIcon(farCalendarDays);
export const CalendarX = faIcon(farCalendarXmark);
export const Check = faIcon(faCheck);
export const CheckCheck = faIcon(faCheckDouble);
export const CheckCircle = faIcon(farCircleCheck);
export const CheckCircle2 = faIcon(farCircleCheck);
export const ChevronDown = faIcon(faChevronDown);
export const ChevronLeft = faIcon(faChevronLeft);
export const ChevronRight = faIcon(faChevronRight);
export const ChevronUp = faIcon(faChevronUp);
export const CircleDot = faIcon(farCircleDot);
export const ClipboardList = faIcon(faClipboardList);
export const Clock = faIcon(farClock);
export const CloudOff = faIcon(faCloud);
export const WifiOff = faIcon(faLinkSlash);
export const CloudUpload = faIcon(faCloudArrowUp);
export const Coffee = faIcon(faMugHot);
export const Coins = faIcon(faCoins);
export const Columns3 = faIcon(faTableColumns);
export const Construction = faIcon(faHelmetSafety);
export const Copy = faIcon(farCopy);
export const CreditCard = faIcon(faCreditCard);
export const Crown = faIcon(faCrown);
export const DatabaseBackup = faIcon(faDatabase);
export const Delete = faIcon(faDeleteLeft);
export const DollarSign = faIcon(faDollarSign);
export const Download = faIcon(faDownload);
export const Edit = faIcon(farPenToSquare);
export const Edit2 = faIcon(faPen);
export const Edit3 = faIcon(faPencil);
export const Eraser = faIcon(faEraser);
export const Eye = faIcon(farEye);
export const EyeOff = faIcon(farEyeSlash);
export const FileCheck2 = faIcon(faFileCircleCheck);
export const FileClock = faIcon(farFileLines);
export const FileCog = faIcon(faFilePen);
export const FileDown = faIcon(faFileArrowDown);
export const FileSpreadsheet = faIcon(farFileExcel);
export const FileText = faIcon(farFileLines);
export const Filter = faIcon(faFilter);
export const FolderTree = faIcon(faFolderTree);
export const Funnel = faIcon(faFilter);
export const Gift = faIcon(faGift);
export const GitBranch = faIcon(faCodeBranch);
export const GitCompare = faIcon(faCodeBranch);
export const Globe = faIcon(faGlobe);
export const GraduationCap = faIcon(faGraduationCap);
export const HandCoins = faIcon(faHandHoldingDollar);
export const Handshake = faIcon(faHandshake);
export const HardDrive = faIcon(faHardDrive);
export const Hash = faIcon(faHashtag);
export const Heading1 = faIcon(faHeading);
export const Heading2 = faIcon(faHeading);
export const Heading3 = faIcon(faHeading);
export const Heart = faIcon(farHeart);
export const HelpCircle = faIcon(farCircleQuestion);
export const History = faIcon(faClockRotateLeft);
export const Home = faIcon(faHouse);
export const IdCard = faIcon(farIdCard);
export const Image = faIcon(farImage);
export const ImageIcon = faIcon(farImage);
export const Inbox = faIcon(faInbox);
export const Info = faIcon(faCircleInfo);
export const Italic = faIcon(faItalic);
export const Key = faIcon(faKey);
export const KeyRound = faIcon(faKey);
export const Landmark = faIcon(faLandmark);
export const Layers = faIcon(faLayerGroup);
export const Grid2x2 = faIcon(faTableCellsLarge);
export const Grid3x3 = faIcon(faTableCells);
export const LayoutGrid = faIcon(faGrip);
export const LayoutDashboard = faIcon(faTableCellsLarge);
export const LayoutTemplate = faIcon(faObjectGroup);
export const Link = faIcon(faLink);
export const Link2 = faIcon(faLink);
export const LinkIcon = faIcon(faLink);
export const List = faIcon(faList);
export const ListChecks = faIcon(faListCheck);
export const ListOrdered = faIcon(faListOl);
export const ListTree = faIcon(faSitemap);
export const Loader2 = faIcon(faSpinner);
export const Lock = faIcon(faLock);
export const LogIn = faIcon(faRightToBracket);
export const LogOut = faIcon(faRightFromBracket);
export const Mail = faIcon(farEnvelope);
export const MailOpen = faIcon(farEnvelopeOpen);
export const MapPin = faIcon(faLocationDot);
export const Maximize = faIcon(faExpand);
export const Megaphone = faIcon(faBullhorn);
export const Menu = faIcon(faBars);
export const MessageCircle = faIcon(farComment);
export const MessageCircleMore = faIcon(farCommentDots);
export const MessageSquare = faIcon(farMessage);
export const Minus = faIcon(faMinus);
export const MinusCircle = faIcon(faCircleMinus);
export const Monitor = faIcon(faDesktop);
export const Moon = faIcon(farMoon);
export const Package = faIcon(faBox);
export const PackageCheck = faIcon(faBoxOpen);
export const PackageOpen = faIcon(faBoxOpen);
export const PackagePlus = faIcon(faCartFlatbed);
export const PackageX = faIcon(faBoxArchive);
export const Palette = faIcon(faPalette);
export const Paperclip = faIcon(faPaperclip);
export const PartyPopper = faIcon(faChampagneGlasses);
export const Pause = faIcon(faPause);
export const PauseCircle = faIcon(farCirclePause);
export const Pencil = faIcon(faPencil);
export const Percent = faIcon(faPercent);
export const Phone = faIcon(faPhone);
export const PieChart = faIcon(faChartPie);
export const Play = faIcon(faPlay);
export const PlayCircle = faIcon(farCirclePlay);
export const Plug = faIcon(faPlug);
export const Plus = faIcon(faPlus);
export const PlusCircle = faIcon(faCirclePlus);
export const Printer = faIcon(faPrint);
export const QrCode = faIcon(faQrcode);
export const Quote = faIcon(faQuoteLeft);
export const Receipt = faIcon(faReceipt);
export const ReceiptText = faIcon(faReceipt);
export const Redo2 = faIcon(faArrowRotateRight);
export const RefreshCw = faIcon(faRotate);
export const RemoveFormatting = faIcon(faTextSlash);
export const Repeat = faIcon(faRepeat);
export const Rocket = faIcon(faRocket);
export const RotateCcw = faIcon(faRotateLeft);
export const RotateCw = faIcon(faRotateRight);
export const Ruler = faIcon(faRuler);
export const Save = faIcon(faFloppyDisk);
export const Scale = faIcon(faScaleBalanced);
export const ScanBarcode = faIcon(faBarcode);
export const ScanLine = faIcon(faBarcode);
export const ScrollText = faIcon(faScroll);
export const Search = faIcon(faMagnifyingGlass);
export const Send = faIcon(farPaperPlane);
export const Settings = faIcon(faGear);
export const Settings2 = faIcon(faGears);
export const SettingsIcon = faIcon(faGear);
export const Shield = faIcon(faShield);
export const ShieldAlert = faIcon(faShieldHalved);
export const ShieldCheck = faIcon(faShieldHalved);
export const ShieldX = faIcon(faShieldHalved);
export const ShoppingBag = faIcon(faBagShopping);
export const ShoppingCart = faIcon(faCartShopping);
export const SlidersHorizontal = faIcon(faSliders);
export const Smartphone = faIcon(faMobileScreen);
export const Sparkles = faIcon(faWandMagicSparkles);
export const Sprout = faIcon(faSeedling);
export const Star = faIcon(farStar);
export const StickyNote = faIcon(farNoteSticky);
export const Store = faIcon(faStore);
export const Strikethrough = faIcon(faStrikethrough);
export const Sun = faIcon(farSun);
export const Tag = faIcon(faTag);
export const Tags = faIcon(faTags);
export const Ticket = faIcon(faTicket);
export const Timer = faIcon(faStopwatch);
export const ToggleLeft = faIcon(faToggleOff);
export const ToggleRight = faIcon(faToggleOn);
export const Trash2 = faIcon(farTrashCan);
export const TrendingDown = faIcon(faArrowTrendDown);
export const TrendingUp = faIcon(faArrowTrendUp);
export const Trophy = faIcon(faTrophy);
export const Truck = faIcon(faTruck);
export const Underline = faIcon(faUnderline);
export const Undo2 = faIcon(faRotateLeft);
export const Unlink = faIcon(faLinkSlash);
export const Unlock = faIcon(faLockOpen);
export const Upload = faIcon(faUpload);
export const User = faIcon(farUser);
export const UserCheck = faIcon(faUserCheck);
export const UserCircle2 = faIcon(farCircleUser);
export const UserCog = faIcon(faUserGear);
export const UserPlus = faIcon(faUserPlus);
export const UserX = faIcon(faUserXmark);
export const Users = faIcon(faUsers);
export const Video = faIcon(faVideo);
export const Wallet = faIcon(faWallet);
export const Waves = faIcon(faWater);
export const Wrench = faIcon(faWrench);
export const X = faIcon(faXmark);
export const XCircle = faIcon(farCircleXmark);
export const Zap = faIcon(faBolt);
export const ZoomIn = faIcon(faMagnifyingGlassPlus);
export const ZoomOut = faIcon(faMagnifyingGlassMinus);
