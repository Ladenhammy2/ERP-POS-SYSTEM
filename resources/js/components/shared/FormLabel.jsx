import React from 'react';
import {
    User,
    Mail,
    Lock,
    Phone,
    Building2,
    Shield,
    Activity,
    Calendar,
    Coins,
    Hash,
    FileText,
    MapPin,
    Globe,
    Briefcase,
    Landmark,
    CreditCard,
    Tag,
} from 'lucide-react';
import { useT } from './LocaleProvider';

const iconMap = {
    Name: User,
    Email: Mail,
    Password: Lock,
    Phone: Phone,
    Department: Building2,
    Role: Shield,
    Status: Activity,
    'Start Date': Calendar,
    'End Date': Calendar,
    Currency: Coins,
    Code: Hash,
    Description: FileText,
    Address: MapPin,
    City: MapPin,
    'State / Province': MapPin,
    'Postal Code': Mail,
    Country: Globe,
    Website: Globe,
    'Job Title': Briefcase,
    'Tax Number': FileText,
    'Registration Number': FileText,
    'Bank Name': Landmark,
    'Bank Account': CreditCard,
    'Employee #': Hash,
    'First Name': User,
    'Last Name': User,
    'Head of Department': User,
    'Default Currency': Coins,
};

export default function FormLabel({ children, className = '', ...props }) {
    const t = useT();
    const text = String(children).replace(/\s*\*\s*$/, '').trim();
    const Icon = iconMap[text] || Tag;
    const required = /\s*\*\s*$/.test(String(children));
    const label = t(text);

    return (
        <label className={`flex items-center gap-1 sm:gap-2 ${className}`} {...props}>
            <Icon className="w-3 h-3 sm:w-4 sm:h-4 text-indigo-500 dark:text-indigo-400" />
            <span>{label}{required ? ' *' : ''}</span>
        </label>
    );
}
