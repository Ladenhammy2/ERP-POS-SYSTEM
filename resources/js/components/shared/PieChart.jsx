import React from 'react';
import ReactApexChart from 'react-apexcharts';
import { useCurrencyFormatter } from './useCurrencyFormatter';
import useMediaQuery from './useMediaQuery';

export default function PieChart({ data = [], height = 280 }) {
    const { formatAmount } = useCurrencyFormatter();
    const isMobile = useMediaQuery('(max-width: 767px)');
    const chartHeight = isMobile ? Math.min(height, 230) : height;

    const labels = data.map((d) => d.label);
    const values = data.map((d) => d.value);
    const total = values.reduce((a, b) => a + b, 0);

    const options = {
        chart: {
            type: 'donut',
            toolbar: { show: false },
            fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
            parentHeightOffset: 0,
        },
        labels,
        dataLabels: {
            enabled: true,
            style: { fontSize: isMobile ? '9px' : '11px' },
            dropShadow: { enabled: false },
        },
        legend: {
            position: 'bottom',
            fontSize: '11px',
            markers: { width: 8, height: 8, radius: 4 },
        },
        tooltip: {
            y: {
                formatter: (value) => `${formatAmount(value)} (${((value / total) * 100).toFixed(1)}%)`,
            },
            theme: 'dark',
        },
        stroke: {
            width: 2,
            colors: ['transparent'],
        },
        plotOptions: {
            pie: {
                donut: {
                    size: '65%',
                    labels: {
                        show: true,
                        total: {
                            show: true,
                            label: 'Total',
                            formatter: () => formatAmount(total),
                            fontSize: isMobile ? '12px' : '14px',
                            style: { fontSize: isMobile ? '12px' : '14px', fontWeight: 600 },
                        },
                    },
                },
            },
        },
        theme: {
            mode: document.documentElement.classList.contains('dark') ? 'dark' : 'light',
            palette: 'palette2',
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
            <ReactApexChart options={options} series={values} type="donut" height={chartHeight} />
        </div>
    );
}
