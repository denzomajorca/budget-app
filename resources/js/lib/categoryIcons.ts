import {
    ArrowLeftRight,
    Baby,
    Banknote,
    Bike,
    Bus,
    Car,
    CircleDollarSign,
    CreditCard,
    Dumbbell,
    Fuel,
    Gift,
    GraduationCap,
    HandCoins,
    HeartPulse,
    House,
    Landmark,
    LineChart,
    PawPrint,
    Phone,
    PiggyBank,
    Plane,
    Receipt,
    Scissors,
    ShieldCheck,
    ShoppingBag,
    ShoppingCart,
    Ticket,
    Utensils,
    Wifi,
    Wrench,
    Zap,
    type LucideIcon,
} from 'lucide-vue-next';

/** First match wins, so the more specific words come first. */
const rules: [RegExp, LucideIcon][] = [
    [/credit card payment|transfer/, ArrowLeftRight],
    [/paycheck|salary|income|interest|dividend|bonus|refund/, Banknote],
    [/grocer/, ShoppingCart],
    [/delivery/, Bike],
    [/dining|restaurant|food|coffee|bar\b|lunch/, Utensils],
    [/\bgas\b|fuel/, Fuel],
    [/insurance/, ShieldCheck],
    [/mortgage|rent\b|loan|room2go/, HandCoins],
    [/parking|toll|car\b|auto|vehicle/, Car],
    [/airfare|travel|hotel|vacation|flight/, Plane],
    [/bus\b|train|transit|uber|taxi|transport/, Bus],
    [/internet|cable|wifi|streaming/, Wifi],
    [/phone|mobile|cell/, Phone],
    [/electric|utilit|water|power|sewer|trash/, Zap],
    [/doctor|health|medical|pharmac|dent|vision/, HeartPulse],
    [/gym|fitness|sport/, Dumbbell],
    [/hair|beauty|personal|spa\b/, Scissors],
    [/pet|vet\b/, PawPrint],
    [/kid|child|baby/, Baby],
    [/school|education|tuition|book/, GraduationCap],
    [/gift|donat|charit/, Gift],
    [/entertain|movie|music|game|fun|hobb/, Ticket],
    [/repair|maintenance|improvement|service/, Wrench],
    [/saving/, PiggyBank],
    [/shop|cloth|amazon|electronic/, ShoppingBag],
    [/home|house|furnish/, House],
    [/fee|tax|bank/, Landmark],
    [/bill|subscription/, Receipt],
];

/** An icon for a category such as "Food and Dining › Groceries"; the subcategory is tried before the main one. */
export function categoryIcon(label: string | null | undefined): LucideIcon {
    const parts = (label ?? '').toLowerCase().split('›').reverse();
    for (const part of parts) {
        const hit = rules.find(([re]) => re.test(part));
        if (hit) return hit[1];
    }
    return CircleDollarSign;
}

export function accountIcon(type: string): LucideIcon {
    const t = type.toLowerCase();
    if (/card/.test(t)) return CreditCard;
    if (/saving/.test(t)) return PiggyBank;
    if (/invest|401|ira|broker/.test(t)) return LineChart;
    if (/loan|mortgage/.test(t)) return HandCoins;
    return Landmark;
}
