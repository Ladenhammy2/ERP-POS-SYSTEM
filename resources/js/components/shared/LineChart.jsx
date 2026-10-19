import React from 'react';
import ReactApexChart from 'react-apexcharts';
import { useCurrencyFormatter } from './useCurrencyFormatter';
import useMediaQuery from './useMediaQuery';

export default function LineChart({ data = [], height = 220 }) {
    const { formatAmount, formatCurrency } = useCurrencyFormatter();
    const isMobile = useMediaQuery('(max-width: 767px)');
    const chartHeight = isMobile ? Math.min(height, 220) : height;
    const labels = data[0]?.data?.map((d) => d.label) || [];

    const currencies = [...new Set(data.map((s) => s.currency).filter(Boolean))];
    const hasDualCurrency = currencies.length >= 2;

    const series = data.map((s) => ({
        name: s.currency ? `${s.name} (${s.currency})` : s.name,
        data: s.data.map((d) => d.value),
    }));

    const colors = data.map((s) => s.color);

    const buildYaxis = () => {
        if (!hasDualCurrency) {
            return {
                labels: {
                    style: { colors: '#64748b', fontSize: '10px' },
                    formatter: (value) => formatAmount(value),
                },
            };
        }

        const yaxes = currencies.map((currency, index) => ({
            seriesName: data.filter((s) => s.currency === currency).map((s) => `${s.name} (${s.currency})`),
            opposite: index > 0,
            labels: {
                style: { colors: '#64748b', fontSize: '10px' },
                formatter: (value) => formatAmount(value),
            },
            axisBorder: { show: true, color: colors[data.findIndex((s) => s.currency === currency)] || '#64748b' },
        }));

        return yaxes;
    };

    const buildTooltipFormatter = () => {
        return {
            shared: true,
            intersect: false,
            y: {
                formatter: (value, { seriesIndex }) => {
                    const currency = data[seriesIndex]?.currency;
                    return currency ? formatCurrency(value, currency) : formatAmount(value);
                },
            },
            theme: 'dark',
        };
    };

    const options = {
        chart: {
            type: 'area',
            toolbar: { show: false },
            fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
            parentHeightOffset: 0,
        },
        colors,
        dataLabels: { enabled: false },
        stroke: {
            curve: 'smooth',
            width: 2,
        },
        fill: {
            type: 'gradient',
            gradient: {
                shadeIntensity: 1,
                opacityFrom: 0.35,
                opacityTo: 0.05,
                stops: [0, 100],
            },
        },
        xaxis: {
            categories: labels,
            labels: {
                style: {
                    colors: '#64748b',
                    fontSize: '10px',
                },
                rotate: isMobile ? -45 : 0,
                hideOverlappingLabels: true,
                trim: true,
            },
            axisBorder: { show: false },
            axisTicks: { show: false },
        },
        yaxis: buildYaxis(),
        grid: {
            borderColor: '#e2e8f0',
            strokeDashArray: 4,
            yaxis: { lines: { show: true } },
            // `padding: undefined` wipes the default padding object on
            // updateOptions merges and crashes ApexCharts v6 (gridPad.left).
            ...(isMobile ? { padding: { left: 0, right: 4 } } : {}),
        },
        legend: {
            position: 'top',
            horizontalAlign: 'right',
            fontSize: '11px',
            markers: { radius: 6, width: 6, height: 6 },
        },
        tooltip: buildTooltipFormatter(),
        markers: {
            size: isMobile ? 0 : 4,
            strokeWidth: 0,
            hover: { size: 5 },
        },
        theme: {
            mode: document.documentElement.classList.contains('dark') ? 'dark' : 'light',
        },
    };

    if (data.length === 0) {
        return (
            <div className="flex items-center justify-center text-sm text-gray-400 dark:text-slate-500" style={{ height: `${chartHeight}px` }}>
                No data available.
            </div>
        );
    }

    return (
        <div style={{ height: `${chartHeight}px`, width: '100%' }}>
            <ReactApexChart options={options} series={series} type="area" height={chartHeight} />
        </div>
    );
}
