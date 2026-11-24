import React, { useEffect, useState } from 'react';
import Button from '../../../components/shared/Button';
import { FormSection, FormLabel, AsyncSelect, DateChooser, useT } from '../../../components/shared';

function getAllTimezones() {
    try {
        const supported = Intl.supportedValuesOf('timeZone');
        if (supported && supported.length > 0) return supported;
    } catch {
        // fallback below
    }

    return [
        'Africa/Abidjan','Africa/Accra','Africa/Addis_Ababa','Africa/Algiers','Africa/Asmara','Africa/Asmera','Africa/Bamako','Africa/Bangui','Africa/Banjul','Africa/Bissau','Africa/Blantyre','Africa/Brazzaville','Africa/Bujumbura','Africa/Cairo','Africa/Casablanca','Africa/Ceuta','Africa/Conakry','Africa/Dakar','Africa/Dar_es_Salaam','Africa/Djibouti','Africa/Douala','Africa/El_Aaiun','Africa/Freetown','Africa/Gaborone','Africa/Harare','Africa/Johannesburg','Africa/Juba','Africa/Kampala','Africa/Khartoum','Africa/Kigali','Africa/Kinshasa','Africa/Lagos','Africa/Libreville','Africa/Lome','Africa/Luanda','Africa/Lubumbashi','Africa/Lusaka','Africa/Malabo','Africa/Maputo','Africa/Maseru','Africa/Mbabane','Africa/Mogadishu','Africa/Monrovia','Africa/Nairobi','Africa/Ndjamena','Africa/Niamey','Africa/Nouakchott','Africa/Ouagadougou','Africa/Porto-Novo','Africa/Sao_Tome','Africa/Timbuktu','Africa/Tripoli','Africa/Tunis','Africa/Windhoek',
        'America/Adak','America/Anchorage','America/Anguilla','America/Antigua','America/Araguaina','America/Argentina/Buenos_Aires','America/Argentina/Catamarca','America/Argentina/ComodRivadavia','America/Argentina/Cordoba','America/Argentina/Jujuy','America/Argentina/La_Rioja','America/Argentina/Mendoza','America/Argentina/Rio_Gallegos','America/Argentina/Salta','America/Argentina/San_Juan','America/Argentina/San_Luis','America/Argentina/Tucuman','America/Argentina/Ushuaia','America/Aruba','America/Asuncion','America/Atikokan','America/Atka','America/Bahia','America/Bahia_Banderas','America/Barbados','America/Belem','America/Belize','America/Blanc-Sablon','America/Boa_Vista','America/Bogota','America/Boise','America/Buenos_Aires','America/Cambridge_Bay','America/Campo_Grande','America/Cancun','America/Caracas','America/Catamarca','America/Cayenne','America/Cayman','America/Chicago','America/Chihuahua','America/Coral_Harbour','America/Cordoba','America/Costa_Rica','America/Creston','America/Cuiaba','America/Curacao','America/Danmarkshavn','America/Dawson','America/Dawson_Creek','America/Denver','America/Detroit','America/Dominica','America/Edmonton','America/Eirunepe','America/El_Salvador','America/Ensenada','America/Fortaleza','America/Fort_Nelson','America/Fort_Wayne','America/Glace_Bay','America/Godthab','America/Goose_Bay','America/Grand_Turk','America/Grenada','America/Guadeloupe','America/Guatemala','America/Guayaquil','America/Guyana','America/Halifax','America/Havana','America/Hermosillo','America/Indiana/Indianapolis','America/Indiana/Knox','America/Indiana/Marengo','America/Indiana/Petersburg','America/Indiana/Tell_City','America/Indiana/Vevay','America/Indiana/Vincennes','America/Indiana/Winamac','America/Indianapolis','America/Inuvik','America/Iqaluit','America/Jamaica','America/Jujuy','America/Juneau','America/Kentucky/Louisville','America/Kentucky/Monticello','America/Knox_IN','America/Kralendijk','America/La_Paz','America/Lima','America/Los_Angeles','America/Louisville','America/Lower_Princes','America/Maceio','America/Managua','America/Manaus','America/Marigot','America/Martinique','America/Matamoros','America/Mazatlan','America/Mendoza','America/Menominee','America/Merida','America/Metlakatla','America/Mexico_City','America/Miquelon','America/Moncton','America/Monterrey','America/Montevideo','America/Montreal','America/Montserrat','America/Nassau','America/New_York','America/Nipigon','America/Nome','America/Noronha','America/North_Dakota/Beulah','America/North_Dakota/Center','America/North_Dakota/New_Salem','America/Nuuk','America/Ojinaga','America/Panama','America/Pangnirtung','America/Paramaribo','America/Phoenix','America/Port-au-Prince','America/Port_of_Spain','America/Porto_Acre','America/Porto_Velho','America/Puerto_Rico','America/Punta_Arenas','America/Rainy_River','America/Rankin_Inlet','America/Recife','America/Regina','America/Resolute','America/Rio_Branco','America/Rosario','America/Santa_Isabel','America/Santarem','America/Santiago','America/Santo_Domingo','America/Sao_Paulo','America/Scoresbysund','America/Shiprock','America/Sitka','America/St_Barthelemy','America/St_Johns','America/St_Kitts','America/St_Lucia','America/St_Thomas','America/St_Vincent','America/Swift_Current','America/Tegucigalpa','America/Thule','America/Thunder_Bay','America/Tijuana','America/Toronto','America/Tortola','America/Vancouver','America/Virgin','America/Whitehorse','America/Winnipeg','America/Yakutat','America/Yellowknife',
        'Antarctica/Casey','Antarctica/Davis','Antarctica/DumontDUrville','Antarctica/Macquarie','Antarctica/Mawson','Antarctica/McMurdo','Antarctica/Palmer','Antarctica/Rothera','Antarctica/South_Pole','Antarctica/Syowa','Antarctica/Troll','Antarctica/Vostok',
        'Arctic/Longyearbyen',
        'Asia/Aden','Asia/Almaty','Asia/Amman','Asia/Anadyr','Asia/Aqtau','Asia/Aqtobe','Asia/Ashgabat','Asia/Ashkhabad','Asia/Atyrau','Asia/Baghdad','Asia/Bahrain','Asia/Baku','Asia/Bangkok','Asia/Barnaul','Asia/Beirut','Asia/Bishkek','Asia/Brunei','Asia/Calcutta','Asia/Chita','Asia/Choibalsan','Asia/Chongqing','Asia/Chungking','Asia/Colombo','Asia/Dacca','Asia/Damascus','Asia/Dhaka','Asia/Dili','Asia/Dubai','Asia/Dushanbe','Asia/Famagusta','Asia/Gaza','Asia/Harbin','Asia/Hebron','Asia/Ho_Chi_Minh','Asia/Hong_Kong','Asia/Hovd','Asia/Irkutsk','Asia/Istanbul','Asia/Jakarta','Asia/Jayapura','Asia/Jerusalem','Asia/Kabul','Asia/Kamchatka','Asia/Karachi','Asia/Kashgar','Asia/Kathmandu','Asia/Katmandu','Asia/Khandyga','Asia/Kolkata','Asia/Krasnoyarsk','Asia/Kuala_Lumpur','Asia/Kuching','Asia/Kuwait','Asia/Macao','Asia/Macau','Asia/Magadan','Asia/Makassar','Asia/Manila','Asia/Muscat','Asia/Nicosia','Asia/Novokuznetsk','Asia/Novosibirsk','Asia/Omsk','Asia/Oral','Asia/Phnom_Penh','Asia/Pontianak','Asia/Pyongyang','Asia/Qatar','Asia/Qostanay','Asia/Qyzylorda','Asia/Rangoon','Asia/Riyadh','Asia/Saigon','Asia/Sakhalin','Asia/Samarkand','Asia/Seoul','Asia/Shanghai','Asia/Singapore','Asia/Srednekolymsk','Asia/Taipei','Asia/Tashkent','Asia/Tbilisi','Asia/Tehran','Asia/Tel_Aviv','Asia/Thimbu','Asia/Thimphu','Asia/Tokyo','Asia/Tomsk','Asia/Ujung_Pandang','Asia/Ulaanbaatar','Asia/Ulan_Bator','Asia/Urumqi','Asia/Ust-Nera','Asia/Vientiane','Asia/Vladivostok','Asia/Yakutsk','Asia/Yangon','Asia/Yekaterinburg','Asia/Yerevan',
        'Atlantic/Azores','Atlantic/Bermuda','Atlantic/Canary','Atlantic/Cape_Verde','Atlantic/Faeroe','Atlantic/Faroe','Atlantic/Jan_Mayen','Atlantic/Madeira','Atlantic/Reykjavik','Atlantic/South_Georgia','Atlantic/St_Helena','Atlantic/Stanley',
        'Australia/Adelaide','Australia/Brisbane','Australia/Broken_Hill','Australia/Canberra','Australia/Currie','Australia/Darwin','Australia/Eucla','Australia/Hobart','Australia/Lindeman','Australia/Lord_Howe','Australia/Melbourne','Australia/NSW','Australia/North','Australia/Perth','Australia/Queensland','Australia/South','Australia/Sydney','Australia/Tasmania','Australia/Victoria','Australia/West','Australia/Yancowinna',
        'Europe/Amsterdam','Europe/Andorra','Europe/Astrakhan','Europe/Athens','Europe/Belfast','Europe/Belgrade','Europe/Berlin','Europe/Bratislava','Europe/Brussels','Europe/Bucharest','Europe/Budapest','Europe/Busingen','Europe/Chisinau','Europe/Copenhagen','Europe/Dublin','Europe/Gibraltar','Europe/Guernsey','Europe/Helsinki','Europe/Isle_of_Man','Europe/Istanbul','Europe/Jersey','Europe/Kaliningrad','Europe/Kiev','Europe/Kirov','Europe/Lisbon','Europe/Ljubljana','Europe/London','Europe/Luxembourg','Europe/Madrid','Europe/Malta','Europe/Mariehamn','Europe/Minsk','Europe/Monaco','Europe/Moscow','Europe/Nicosia','Europe/Oslo','Europe/Paris','Europe/Podgorica','Europe/Prague','Europe/Riga','Europe/Rome','Europe/Samara','Europe/San_Marino','Europe/Sarajevo','Europe/Saratov','Europe/Simferopol','Europe/Skopje','Europe/Sofia','Europe/Stockholm','Europe/Tallinn','Europe/Tirane','Europe/Tiraspol','Europe/Ulyanovsk','Europe/Uzhgorod','Europe/Vaduz','Europe/Vatican','Europe/Vienna','Europe/Vilnius','Europe/Volgograd','Europe/Warsaw','Europe/Zagreb','Europe/Zaporozhye','Europe/Zurich',
        'Indian/Antananarivo','Indian/Chagos','Indian/Christmas','Indian/Cocos','Indian/Comoro','Indian/Kerguelen','Indian/Mahe','Indian/Maldives','Indian/Mauritius','Indian/Mayotte','Indian/Reunion',
        'Pacific/Apia','Pacific/Auckland','Pacific/Bougainville','Pacific/Chatham','Pacific/Chuuk','Pacific/Easter','Pacific/Efate','Pacific/Enderbury','Pacific/Fakaofo','Pacific/Fiji','Pacific/Funafuti','Pacific/Galapagos','Pacific/Gambier','Pacific/Guadalcanal','Pacific/Guam','Pacific/Honolulu','Pacific/Johnston','Pacific/Kiritimati','Pacific/Kosrae','Pacific/Kwajalein','Pacific/Majuro','Pacific/Marquesas','Pacific/Midway','Pacific/Nauru','Pacific/Niue','Pacific/Norfolk','Pacific/Noumea','Pacific/Pago_Pago','Pacific/Palau','Pacific/Pitcairn','Pacific/Pohnpei','Pacific/Ponape','Pacific/Port_Moresby','Pacific/Rarotonga','Pacific/Saipan','Pacific/Samoa','Pacific/Tahiti','Pacific/Tarawa','Pacific/Tongatapu','Pacific/Truk','Pacific/Wake','Pacific/Wallis','Pacific/Yap',
        'UTC',
    ];
}

const allTimezones = getAllTimezones();

const timezoneGroups = allTimezones.reduce((acc, tz) => {
    const region = tz.split('/')[0];
    if (!acc[region]) acc[region] = [];
    acc[region].push(tz);
    return acc;
}, {});

const sortedRegions = Object.keys(timezoneGroups).sort();

const dateFormats = [
    'Y-m-d',
    'd/m/Y',
    'm/d/Y',
    'd-M-Y',
    'm-d-Y',
    'F j, Y',
    'j F Y',
];

export default function CompanyForm({ company, onSubmit, onCancel, loading, user, readOnly = false }) {
    const t = useT();
    const [form, setForm] = useState({
        name: '',
        legal_name: '',
        email: '',
        phone: '',
        website: '',
        address: '',
        city: '',
        state: '',
        postal_code: '',
        country: '',
        tax_number: '',
        registration_number: '',
        default_currency_code: '',
        timezone: '',
        date_format: '',
        currency_symbol_position: 'after',
        default_retail_profit_percent: '',
        default_wholesale_profit_percent: '',
        fiscal_year_start: '',
        logo_path: '',
        letterhead_path: '',
        description: '',
        is_active: true,
    });
    const [logoFile, setLogoFile] = useState(null);
    const [letterheadFile, setLetterheadFile] = useState(null);
    const [preview, setPreview] = useState(null);
    const [letterheadPreview, setLetterheadPreview] = useState(null);
    const [tzSearch, setTzSearch] = useState('');

    useEffect(() => {
        setLogoFile(null);
        setLetterheadFile(null);

        if (company) {
            setForm({
                name: company.name || '',
                legal_name: company.legal_name || '',
                email: company.email || '',
                phone: company.phone || '',
                website: company.website || '',
                address: company.address || '',
                city: company.city || '',
                state: company.state || '',
                postal_code: company.postal_code || '',
                country: company.country || '',
                tax_number: company.tax_number || '',
                registration_number: company.registration_number || '',
                default_currency_code: company.default_currency_code || '',
                timezone: company.timezone || '',
                date_format: company.date_format || '',
                currency_symbol_position: company.currency_symbol_position || 'after',
                default_retail_profit_percent: company.default_retail_profit_percent ?? '',
                default_wholesale_profit_percent: company.default_wholesale_profit_percent ?? '',
                fiscal_year_start: company.fiscal_year_start || '',
                logo_path: company.logo_path || '',
                letterhead_path: company.letterhead_path || '',
                description: company.description || '',
                is_active: company.is_active ?? true,
            });
            setPreview(company.logo_path || null);
            setLetterheadPreview(company.letterhead_path || null);
            return;
        }

        setPreview(null);
        setLetterheadPreview(null);
    }, [company]);

    useEffect(() => {
        if (!logoFile) return;
        const url = URL.createObjectURL(logoFile);
        setPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [logoFile]);

    useEffect(() => {
        if (!letterheadFile) return;
        const url = URL.createObjectURL(letterheadFile);
        setLetterheadPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [letterheadFile]);

    const handleChange = (e) => {
        const { name, value, type, checked } = e.target;
        setForm((prev) => ({ ...prev, [name]: type === 'checkbox' ? checked : value }));
    };

    const handleFileChange = (e) => {
        const file = e.target.files[0];
        if (file) {
            setLogoFile(file);
        }
    };

    const handleLetterheadChange = (e) => {
        const file = e.target.files[0];
        if (file) {
            setLetterheadFile(file);
        }
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        const data = new FormData();
        Object.entries(form).forEach(([key, value]) => {
            if (key === 'logo_path' || key === 'letterhead_path') return;
            if (value === '' || value === null || value === undefined) return;
            if (key === 'is_active') {
                data.append(key, value ? '1' : '0');
            } else {
                data.append(key, value);
            }
        });
        if (logoFile) {
            data.append('logo', logoFile);
        }
        if (letterheadFile) {
            data.append('letterhead', letterheadFile);
        }
        onSubmit?.(data);
    };

    const inputClass = 'w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none';
    const labelClass = 'block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1';

    // readOnly = view holder without companies.edit — the fieldset disables
    // every native control; custom pickers take `disabled` explicitly.
    return (
        <form onSubmit={handleSubmit} className="space-y-6">
        <fieldset disabled={readOnly} className="contents">
            <FormSection title={t('Basic Information')}>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>Company Name *</FormLabel>
                    <input name="name" required value={form.name} onChange={handleChange} className={inputClass} />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Legal Name')}</FormLabel>
                    <input name="legal_name" value={form.legal_name} onChange={handleChange} className={inputClass} />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Description')}</FormLabel>
                    <textarea name="description" rows={3} value={form.description} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Email')}</FormLabel>
                    <input name="email" type="email" value={form.email} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Phone')}</FormLabel>
                    <input name="phone" value={form.phone} onChange={handleChange} className={inputClass} />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Website')}</FormLabel>
                    <input name="website" type="url" value={form.website} onChange={handleChange} className={inputClass} />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                        <input name="is_active" type="checkbox" checked={form.is_active} onChange={handleChange} disabled={!user?.is_superadmin} title={!user?.is_superadmin ? t('Only the platform owner can suspend or reactivate a business') : ''} className="rounded border-slate-300 dark:border-slate-700 text-indigo-600 focus:ring-indigo-500 disabled:opacity-50" />
                        {t('Active')}{!user?.is_superadmin && <span className="text-xs text-slate-400">{t('(platform owner only)')}</span>}
                    </FormLabel>
                </div>
            </FormSection>

            <FormSection title={t('Address')}>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Address')}</FormLabel>
                    <textarea name="address" rows={2} value={form.address} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('City')}</FormLabel>
                    <input name="city" value={form.city} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('State / Province')}</FormLabel>
                    <input name="state" value={form.state} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Postal Code')}</FormLabel>
                    <input name="postal_code" value={form.postal_code} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Country')}</FormLabel>
                    <input name="country" value={form.country} onChange={handleChange} className={inputClass} />
                </div>
            </FormSection>

            <FormSection title={t('Tax & Registration')}>
                <div>
                    <FormLabel className={labelClass}>{t('Tax Number')}</FormLabel>
                    <input name="tax_number" value={form.tax_number} onChange={handleChange} className={inputClass} />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Registration Number')}</FormLabel>
                    <input name="registration_number" value={form.registration_number} onChange={handleChange} className={inputClass} />
                </div>
            </FormSection>

            <FormSection title={t('Preferences')}>
                <div>
                    <FormLabel className={labelClass}>{t('Default Currency')}</FormLabel>
                    <AsyncSelect
                        value={form.default_currency_code}
                        onChange={(val) => setForm((prev) => ({ ...prev, default_currency_code: val }))}
                        endpoint="api/currencies/search"
                        resolveEndpoint={(id) => `api/currencies/${id}/lookup`}
                        valueKey="code"
                        itemLabel={(c) => c.code || `#${c.id}`}
                        itemSublabel={(c) => c.name || null}
                        placeholder={t('Select currency')}
                        disabled={readOnly}
                    />
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Timezone')}</FormLabel>
                    <input
                        type="text"
                        placeholder={t('Search timezone...')}
                        value={tzSearch}
                        onChange={(e) => setTzSearch(e.target.value)}
                        className={inputClass + ' mb-2'}
                    />
                    <select name="timezone" value={form.timezone} onChange={handleChange} className={inputClass} size={8}>
                        <option value="">{t('Select timezone')}</option>
                        {sortedRegions
                            .filter((region) => !tzSearch || region.toLowerCase().includes(tzSearch.toLowerCase()) || timezoneGroups[region].some((tz) => tz.toLowerCase().includes(tzSearch.toLowerCase())))
                            .map((region) => (
                                <optgroup key={region} label={region}>
                                    {timezoneGroups[region]
                                        .filter((tz) => !tzSearch || tz.toLowerCase().includes(tzSearch.toLowerCase()))
                                        .map((tz) => (
                                            <option key={tz} value={tz}>{tz}</option>
                                        ))}
                                </optgroup>
                            ))}
                    </select>
                    {form.timezone && (
                        <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                            {t('Current')}: {form.timezone} (UTC{(() => {
                                try {
                                    const offset = new Intl.DateTimeFormat('en-US', { timeZone: form.timezone, timeZoneName: 'shortOffset' }).formatToParts(new Date()).find((p) => p.type === 'timeZoneName')?.value || '';
                                    return offset.replace('GMT', '');
                                } catch { return ''; }
                            })()})
                        </p>
                    )}
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Date Format')}</FormLabel>
                    <select name="date_format" value={form.date_format} onChange={handleChange} className={inputClass}>
                        <option value="">{t('Select date format')}</option>
                        {dateFormats.map((df) => (
                            <option key={df} value={df}>{df}</option>
                        ))}
                    </select>
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Currency Symbol Position')}</FormLabel>
                    <select name="currency_symbol_position" value={form.currency_symbol_position} onChange={handleChange} className={inputClass}>
                        <option value="after">{t('After value (1,234.50 USD)')}</option>
                        <option value="before">{t('Before value (USD 1,234.50)')}</option>
                    </select>
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Default Retail Profit Margin (%)')}</FormLabel>
                    <input name="default_retail_profit_percent" type="number" step="0.01" min="0" max="100" placeholder="0" value={form.default_retail_profit_percent} onChange={handleChange} className={inputClass} />
                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">{t('Used as the default retail profit % when creating new products.')}</p>
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Default Wholesale Profit Margin (%)')}</FormLabel>
                    <input name="default_wholesale_profit_percent" type="number" step="0.01" min="0" max="100" placeholder="0" value={form.default_wholesale_profit_percent} onChange={handleChange} className={inputClass} />
                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">{t('Used as the default wholesale profit % when creating new products.')}</p>
                </div>
                <div>
                    <FormLabel className={labelClass}>{t('Fiscal Year Start')}</FormLabel>
                    <DateChooser
                        name="fiscal_year_start"
                        value={form.fiscal_year_start}
                        onChange={(value) => setForm((prev) => ({ ...prev, fiscal_year_start: value }))}
                        buttonClassName={inputClass}
                        disabled={readOnly}
                    />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Logo')}</FormLabel>
                    {preview && (
                        <img
                            src={preview}
                            alt={t('Company logo')}
                            className="w-24 h-24 object-contain rounded-lg border border-slate-200 dark:border-slate-700 mb-3"
                        />
                    )}
                    <input
                        name="logo"
                        type="file"
                        accept="image/jpeg,image/png,image/jpg,image/gif,image/svg+xml"
                        onChange={handleFileChange}
                        className={inputClass}
                    />
                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">{t('Accepted: jpg, png, gif, svg. Max 2MB.')}</p>
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className={labelClass}>{t('Company Letterhead')}</FormLabel>
                    {letterheadPreview && (
                        <img
                            src={letterheadPreview}
                            alt={t('Company letterhead')}
                            className="w-full max-h-32 object-contain rounded-lg border border-slate-200 dark:border-slate-700 mb-3"
                        />
                    )}
                    <input
                        name="letterhead"
                        type="file"
                        accept="image/jpeg,image/png,image/jpg,image/gif,image/svg+xml"
                        onChange={handleLetterheadChange}
                        className={inputClass}
                    />
                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">{t('A banner image displayed at the top of invoice PDFs. Accepted: jpg, png, gif, svg. Max 2MB.')}</p>
                </div>
            </FormSection>

        </fieldset>
            {!readOnly && (
                <div className="flex justify-end gap-3 pt-2">
                    <Button type="button" variant="danger_outline" onClick={onCancel}>
                        {t('Cancel')}
                    </Button>
                    <Button type="submit" variant="primary" disabled={loading}>
                        {loading ? t('Saving...') : company ? t('Update Company') : t('Create Company')}
                    </Button>
                </div>
            )}
        </form>
    );
}
