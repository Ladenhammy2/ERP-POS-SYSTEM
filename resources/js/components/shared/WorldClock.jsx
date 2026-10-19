import React, { useState, useEffect } from 'react';
import { Clock, Globe } from 'lucide-react';

const TIMEZONES = [
    { city: 'UTC', tz: 'UTC', region: 'Universal' },
    { city: 'New York', tz: 'America/New_York', region: 'America' },
    { city: 'London', tz: 'Europe/London', region: 'Europe' },
    { city: 'Paris', tz: 'Europe/Paris', region: 'Europe' },
    { city: 'Dubai', tz: 'Asia/Dubai', region: 'Asia' },
    { city: 'Nairobi', tz: 'Africa/Nairobi', region: 'Africa' },
    { city: 'Mumbai', tz: 'Asia/Kolkata', region: 'Asia' },
    { city: 'Singapore', tz: 'Asia/Singapore', region: 'Asia' },
    { city: 'Tokyo', tz: 'Asia/Tokyo', region: 'Asia' },
    { city: 'Sydney', tz: 'Australia/Sydney', region: 'Australia' },
    { city: 'Los Angeles', tz: 'America/Los_Angeles', region: 'America' },
    { city: 'São Paulo', tz: 'America/Sao_Paulo', region: 'America' },
];

function getTimeParts(tz, now) {
    const time = new Intl.DateTimeFormat('en-US', {
        timeZone: tz,
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false,
    }).format(now);

    const date = new Intl.DateTimeFormat('en-US', {
        timeZone: tz,
        weekday: 'short',
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }).format(now);

    const offset = new Intl.DateTimeFormat('en-US', {
        timeZone: tz,
        timeZoneName: 'shortOffset',
    })
        .formatToParts(now)
        .find((p) => p.type === 'timeZoneName')?.value || '';

    return { time, date, offset };
}

function ClockCard({ city, region, tz, now }) {
    const { time, date, offset } = getTimeParts(tz, now);
    const seconds = now.getSeconds();
    const minutes = now.getMinutes();
    const hours = new Intl.DateTimeFormat('en-US', {
        timeZone: tz,
        hour: 'numeric',
        hour12: false,
    }).format(now);

    const hourDeg = (parseInt(hours, 10) % 12) * 30 + (minutes / 60) * 30;
    const minuteDeg = minutes * 6 + (seconds / 60) * 6;
    const secondDeg = seconds * 6;

    return (
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5 flex items-center gap-4 hover:border-indigo-300 dark:hover:border-indigo-700 transition">
            {/* Analog clock face */}
            <div className="relative w-16 h-16 rounded-full border-2 border-slate-200 dark:border-slate-700 flex-shrink-0">
                {/* Hour markers */}
                {[12, 3, 6, 9].map((num, i) => (
                    <div
                        key={num}
                        className="absolute text-[8px] font-semibold text-slate-400 dark:text-slate-500"
                        style={{
                            top: i === 0 ? '2px' : i === 2 ? 'auto' : '50%',
                            bottom: i === 2 ? '2px' : 'auto',
                            left: i === 3 ? 'auto' : i === 1 ? '2px' : '50%',
                            right: i === 3 ? '2px' : 'auto',
                            transform: i === 0 || i === 2 ? 'translateX(-50%)' : i === 1 || i === 3 ? 'translateY(-50%)' : 'translate(-50%, -50%)',
                        }}
                    >
                        {num}
                    </div>
                ))}
                {/* Center dot */}
                <div className="absolute top-1/2 left-1/2 w-1.5 h-1.5 -translate-x-1/2 -translate-y-1/2 rounded-full bg-indigo-500 z-10" />
                {/* Hour hand */}
                <div
                    className="absolute top-1/2 left-1/2 origin-bottom w-[2px] h-5 bg-slate-700 dark:bg-slate-300 rounded-full"
                    style={{ transform: `translate(-50%, -100%) rotate(${hourDeg}deg)`, transformOrigin: 'bottom center' }}
                />
                {/* Minute hand */}
                <div
                    className="absolute top-1/2 left-1/2 origin-bottom w-[1.5px] h-7 bg-slate-500 dark:bg-slate-400 rounded-full"
                    style={{ transform: `translate(-50%, -100%) rotate(${minuteDeg}deg)`, transformOrigin: 'bottom center' }}
                />
                {/* Second hand */}
                <div
                    className="absolute top-1/2 left-1/2 origin-bottom w-[1px] h-7 bg-indigo-500 rounded-full"
                    style={{ transform: `translate(-50%, -100%) rotate(${secondDeg}deg)`, transformOrigin: 'bottom center' }}
                />
            </div>

            {/* Digital display */}
            <div className="flex-1 min-w-0">
                <div className="flex items-center gap-2">
                    <h3 className="text-sm font-semibold text-gray-800 dark:text-white truncate">{city}</h3>
                    <span className="text-[10px] font-medium px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400">
                        {offset}
                    </span>
                </div>
                <p className="text-xs text-gray-400 dark:text-slate-500">{region}</p>
                <p className="text-lg font-mono font-semibold text-indigo-600 dark:text-indigo-400 mt-1 tabular-nums">
                    {time}
                </p>
                <p className="text-xs text-gray-500 dark:text-slate-400">{date}</p>
            </div>
        </div>
    );
}

export default function WorldClock() {
    const [now, setNow] = useState(new Date());

    useEffect(() => {
        const interval = setInterval(() => {
            setNow(new Date());
        }, 1000);
        return () => clearInterval(interval);
    }, []);

    return (
        <div className="space-y-6">
            <div className="flex items-start justify-between flex-wrap gap-4">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white flex items-center gap-2">
                        <Globe className="w-5 h-5 text-indigo-500" />
                        World Clock
                    </h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">
                        Live time across major cities around the world
                    </p>
                </div>
                <div className="flex items-center gap-2 text-sm text-gray-500 dark:text-slate-400">
                    <Clock className="w-4 h-4 animate-pulse text-indigo-500" />
                    <span className="font-mono tabular-nums">
                        {new Intl.DateTimeFormat('en-US', {
                            hour: '2-digit',
                            minute: '2-digit',
                            second: '2-digit',
                            hour12: false,
                        }).format(now)}
                    </span>
                    <span className="text-gray-400 dark:text-slate-500">local time</span>
                </div>
            </div>

            <div className="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                {TIMEZONES.map((tz) => (
                    <ClockCard key={tz.tz} {...tz} now={now} />
                ))}
            </div>
        </div>
    );
}
