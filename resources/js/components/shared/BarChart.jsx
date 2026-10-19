import React from 'react';
import ReactApexChart from 'react-apexcharts';
import { useCurrencyFormatter } from './useCurrencyFormatter';
import useMediaQuery from './useMediaQuery';

export default function BarChart({ data = [], color = '#f43f5e', height, currency, seriesName = 'Value' }) {
    const { formatAmount, formatCurrency } = useCurrencyFormatter();
    const isMobile = useMediaQuery('(max-width: 767px)');

    const labels = data.map((d) => d.label);
    const values = data.map((d) => d.value);

    const chartHeight = height ?? Math.max(data.length * (isMobile ? 32 : 40) + 60, 180);

    const options = {
        chart: {
            type: 'bar',
            toolbar: { show: false },
            fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
            parentHeightOffset: 0,
        },
        colors: [color],
        plotOptions: {
            bar: {
                borderRadius: 4,
                horizontal: true,
                dataLabels: { position: 'center' },
            },
        },
        dataLabels: {
            enabled: true,
            style: { colors: ['#475569'], fontSize: '11px' },
            formatter: (val) => currency ? formatCurrency(val, currency) : formatAmount(val),
        },
        xaxis: {
            categories: labels,
            labels: {
                style: {
                    colors: '#64748b',
                    fontSize: '10px',
                },
                formatter: (val) => formatAmount(val),
            },
        },
        yaxis: {
            labels: {
                style: {
                    colors: '#64748b',
                    fontSize: '11px',
                },
            },
        },
        grid: {
            borderColor: '#e2e8f0',
            strokeDashArray: 4,
            xaxis: { lines: { show: false } },
        },
        tooltip: {
            y: {
                formatter: (value) => currency ? formatCurrency(value, currency) : formatAmount(value),
            },
            theme: 'dark',
        },
    };

    const series = [{ name: seriesName, data: values }];

    if (data.length === 0) {
        return (
            <div className="flex items-center justify-center text-sm text-gray-400 dark:text-slate-500" style={{ height: `${chartHeight}px` }}>
                No data available.
            </div>
        );
    }

    return (
        <div style={{ height: `${chartHeight}px`, width: '100%' }}>
            <ReactApexChart options={options} series={series} type="bar" height={chartHeight} />
        </div>
    );
}
