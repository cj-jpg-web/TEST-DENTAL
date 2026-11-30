(function () {
    window.ReportPeriods = {
        init(form, prefix, onChange = () => {}) {
            const period = form.querySelector(`#${prefix}Period`);
            const reference = form.querySelector(`#${prefix}ReferenceDate`);
            const from = form.querySelector(`#${prefix}DateFrom`);
            const to = form.querySelector(`#${prefix}DateTo`);
            const iso = date => date.toISOString().slice(0, 10);
            function update() {
                const custom = period.value === 'custom';
                reference.closest('.vd-filter-group').classList.toggle('d-none', custom);
                reference.disabled = custom;
                from.readOnly = to.readOnly = !custom;
                if (!custom && reference.value) {
                    const date = new Date(`${reference.value}T00:00:00Z`);
                    if (!Number.isFinite(date.getTime())) return;
                    let start = new Date(date), end = new Date(date);
                    if (period.value === 'week') {
                        start.setUTCDate(start.getUTCDate() - ((start.getUTCDay() + 6) % 7));
                        end = new Date(start); end.setUTCDate(end.getUTCDate() + 6);
                    } else if (period.value === 'month') {
                        start = new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), 1));
                        end = new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth() + 1, 0));
                    } else if (period.value === 'year') {
                        start = new Date(Date.UTC(date.getUTCFullYear(), 0, 1));
                        end = new Date(Date.UTC(date.getUTCFullYear(), 11, 31));
                    }
                    from.value = iso(start); to.value = iso(end);
                }
                onChange(period.value);
            }
            period.addEventListener('change', update);
            reference.addEventListener('change', update);
            update();
            return { update };
        }
    };
})();
