var colors = ["#727cf5", "#0acf97", "#fa5c7c", "#ffbc00"];

// ----- Total Orders Chart -----
var dataColors = $("#total-orders-chart").data("colors");
var options1 = {
    series: [65],
    chart: { type: "radialBar", height: 81, width: 81, sparkline: { enabled: false } },
    plotOptions: {
        radialBar: {
            offsetY: 0,
            hollow: { margin: 0, size: "50%" },
            dataLabels: {
                name: { show: false },
                value: {
                    offsetY: 5,
                    fontSize: "14px",
                    fontWeight: "600",
                    formatter: (val) => val + "k"
                }
            }
        }
    },
    grid: { padding: { top: -18, bottom: -20, left: -20, right: -20 } },
    colors: dataColors ? dataColors.split(",") : colors
};
new ApexCharts(document.querySelector("#total-orders-chart"), options1).render();

// ----- New Users Chart -----
dataColors = $("#new-users-chart").data("colors");
var options2 = {
    series: [75],
    chart: { type: "radialBar", height: 81, width: 81, sparkline: { enabled: false } },
    plotOptions: {
        radialBar: {
            offsetY: 0,
            hollow: { margin: 0, size: "50%" },
            dataLabels: {
                name: { show: false },
                value: {
                    offsetY: 5,
                    fontSize: "14px",
                    fontWeight: "600",
                    formatter: (val) => val + "k"
                }
            }
        }
    },
    grid: { padding: { top: -18, bottom: -20, left: -20, right: -20 } },
    colors: dataColors ? dataColors.split(",") : colors
};
new ApexCharts(document.querySelector("#new-users-chart"), options2).render();

// ----- Data Visits Donut Chart -----
dataColors = $("#data-visits-chart").data("colors");
var donutOptions = {
    chart: { height: 277, type: "donut" },
    series: [65, 14, 10, 45],
    labels: ["Direct", "Social", "Marketing", "Affiliates"],
    legend: {
        show: true, position: "bottom", horizontalAlign: "center",
        verticalAlign: "middle", floating: false, fontSize: "14px",
        offsetX: 0, offsetY: 7
    },
    stroke: { show: false },
    colors: dataColors ? dataColors.split(",") : colors
};
new ApexCharts(document.querySelector("#data-visits-chart"), donutOptions).render();

// ----- Statistics Chart (Bar Line Combo) -----
dataColors = $("#statistics-chart").data("colors");
var statsOptions = {
    series: [{
        name: "Open Campaign", type: "bar",
        data: [89.25, 98.58, 68.74, 108.87, 77.54, 84.03, 51.24]
    }],
    chart: { height: 301, type: "line", toolbar: { show: false } },
    stroke: { width: 0, curve: "smooth" },
    plotOptions: { bar: { columnWidth: "20%", barHeight: "70%", borderRadius: 5 } },
    xaxis: { categories: ["2019", "2020", "2021", "2022", "2023", "2024", "2025"] },
    colors: dataColors ? dataColors.split(",") : colors
};
new ApexCharts(document.querySelector("#statistics-chart"), statsOptions).render();

// ----- Revenue Chart (Dual Line) -----
dataColors = $("#revenue-chart").data("colors");
var revenueOptions = {
    series: [
        { name: "Total Income", data: [82, 85, 70, 90, 75, 78, 65, 50, 72, 60, 80, 70] },
        { name: "Total Expenses", data: [30, 32, 40, 35, 30, 36, 37, 28, 34, 42, 38, 30] }
    ],
    chart: {
        height: 299,
        type: "line",
        zoom: { enabled: false },
        toolbar: { show: false }
    },
    stroke: { width: 3, curve: "straight" },
    dataLabels: { enabled: false },
    xaxis: { categories: ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"] },
    tooltip: {
        shared: true,
        y: [
            { formatter: (val) => val ? "$" + val.toFixed(2) + "k" : val },
            { formatter: (val) => val ? "$" + val.toFixed(2) + "k" : val }
        ]
    },
    colors: dataColors ? dataColors.split(",") : colors
};
new ApexCharts(document.querySelector("#revenue-chart"), revenueOptions).render();

// ----- ✅ Today Active Chart -----
var todayChart = {
    chart: {
        type: 'line',
        height: 120,
        sparkline: { enabled: true }
    },
    series: [{
        data: [5, 15, 12, 18, 10, 20, 16, 22, 17, 30, 28, 24]
    }],
    stroke: {
        width: 2,
        curve: 'smooth'
    },
    colors: ["#0acf97"]
};
new ApexCharts(document.querySelector("#today-active-chart"), todayChart).render();

// ----- ✅ Total Active Chart -----
var totalChart = {
    chart: {
        type: 'bar',
        height: 120,
        sparkline: { enabled: true }
    },
    series: [{
        data: [40, 45, 50, 38, 60, 55, 62]
    }],
    plotOptions: {
        bar: {
            columnWidth: '60%',
            borderRadius: 4
        }
    },
    colors: ["#fa5c7c"]
};
new ApexCharts(document.querySelector("#total-active-chart"), totalChart).render();
