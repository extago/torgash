/*
 * The Variations tab's table of the product form (_variants-table).
 *
 * The section around the table is this component; the table inside it comes
 * back whole from the server after every change, so whatever must outlive
 * that — the rows that are open, what is typed in them, the sorting — is kept
 * here and put back. A row sends only the fields that were CHANGED: a tab
 * left open for an hour does not put back the stock of an hour ago.
 *
 * The product whose form is open around the table is a row of it too. What
 * is saved there is copied into the form's own fields, and the form's Save
 * saves the open rows first: either one alone would undo the other.
 *
 * Loaded before the deferred Alpine, which it registers with.
 */
document.addEventListener('alpine:init', () => {
    Alpine.data('variantsTable', ({ url, own }) => {
        let root;
        let form;
        let usual = [];      // the rows as the server put them, card headings included
        let drafts = null;   // what stood in the open rows when the table was swapped
        let scrolled = 0;
        let ownStatus = null;
        let passing = false; // the form's own submit, let through after the rows

        const box = () => root.querySelector('#product-variants');
        const row = (id) => root.querySelector(`tr[data-variant="${id}"]`);
        const fields = (id) => [...(row(id)?.querySelectorAll('[data-field]') ?? [])];
        const nameOf = (field) => field.dataset.field + (field.dataset.feature ? `[${field.dataset.feature}]` : '');
        const initial = (field) => field.tagName === 'SELECT'
            ? ([...field.options].find((option) => option.defaultSelected)?.value ?? '')
            : field.defaultValue;
        const changed = (id) => fields(id).filter((field) => field.value !== initial(field));

        // The other values of a list, put in when its row opens.
        const fill = (id) => fields(id).forEach((field) => {
            if (field.tagName !== 'SELECT' || field.dataset.filled) return;
            const options = root.querySelector(`template[data-variant-options="${field.dataset.feature}"]`);
            if (! options) return;
            const value = field.value;
            field.replaceChildren(options.content.cloneNode(true));
            for (const option of field.options) option.defaultSelected = option.value === value;
            field.value = value;
            field.dataset.filled = '1';
        });

        // The product form's own field of the same thing, if it draws one.
        const copyToForm = (name, value) => {
            const field = form?.elements.namedItem(name);
            if (! field || ! ('value' in field)) return;
            field.value = value;
            field.dispatchEvent(new Event('input', { bubbles: true }));
            field.dispatchEvent(new Event('change', { bubbles: true }));
        };

        return {
            open: {},
            sort: { key: null, dir: 'asc' },
            busy: false,
            failed: false,

            get openCount() {
                return Object.keys(this.open).length;
            },

            init() {
                root = this.$el;
                form = root.closest('form');
                this.arrived();

                this.onSaved = (event) => (event.detail.saved ?? []).forEach((id) => { delete this.open[id]; });
                this.beforeSwap = (event) => {
                    if (event.detail.target?.id !== 'product-variants') return;
                    scrolled = box().querySelector('.admin-sticky-head').scrollLeft;
                    drafts = Object.keys(this.open).map((id) => [id, changed(id).map((field) => [nameOf(field), field.value])]);
                };
                this.afterSwap = (event) => {
                    if (event.target.id === 'product-variants') this.arrived();
                };
                document.addEventListener('torgash:variants-saved', this.onSaved);
                document.addEventListener('htmx:beforeSwap', this.beforeSwap);
                document.addEventListener('htmx:afterSwap', this.afterSwap);

                form?.addEventListener('submit', async (event) => {
                    if (passing || event.defaultPrevented) return;
                    if (! Object.keys(this.open).some((id) => changed(id).length)) return;
                    event.preventDefault();
                    const pressed = event.submitter;
                    await this.save();
                    if (this.openCount) { // a row was refused: show which
                        this.tab = 'variations';
                        this.$nextTick(() => row(Object.keys(this.open)[0])?.scrollIntoView({ block: 'center' }));
                        return;
                    }
                    passing = true;
                    form.requestSubmit(pressed && pressed.isConnected ? pressed : undefined);
                    passing = false;
                });
            },

            destroy() {
                document.removeEventListener('torgash:variants-saved', this.onSaved);
                document.removeEventListener('htmx:beforeSwap', this.beforeSwap);
                document.removeEventListener('htmx:afterSwap', this.afterSwap);
            },

            // A table has just been drawn: the first one, or a swapped one.
            arrived() {
                usual = [...box().querySelectorAll('tbody > tr')];

                (drafts ?? []).forEach(([id, typed]) => {
                    if (! this.open[id]) return;
                    if (! row(id)) { delete this.open[id]; return; }
                    fill(id);
                    const by = Object.fromEntries(fields(id).map((field) => [nameOf(field), field]));
                    typed.forEach(([name, value]) => { if (by[name]) by[name].value = value; });
                });
                if (drafts) box().querySelector('.admin-sticky-head').scrollLeft = scrolled;
                drafts = null;

                const status = row(own)?.dataset.status;
                if (ownStatus !== null && status && status !== ownStatus) copyToForm('status', status);
                ownStatus = status ?? ownStatus;

                // Not in this breath: Alpine takes up swapped-in rows a moment
                // later, and passes over one that has been moved meanwhile.
                requestAnimationFrame(() => this.arrange());
            },

            openAt(event, id) {
                if (this.open[id] || event.target.closest('a, button, input, select, textarea, label, .dropdown')) return;
                const cell = event.target.closest('td');
                this.open[id] = true;
                fill(id);
                this.$nextTick(() => (cell?.querySelector('[data-field]') ?? fields(id)[0])?.focus());
            },

            openAll() {
                root.querySelectorAll('tr[data-variant]').forEach((tr) => {
                    this.open[tr.dataset.variant] = true;
                    fill(tr.dataset.variant);
                });
            },

            cancel(id) {
                fields(id).forEach((field) => {
                    field.value = initial(field);
                    if ('word' in field.dataset && field.dataset.firstWord !== undefined) field.dataset.word = field.dataset.firstWord;
                });
                delete this.open[id];
            },

            cancelAt(event) {
                const id = event.target.closest('tr[data-variant]')?.dataset.variant;
                if (id && this.open[id]) this.cancel(id);
            },

            cancelAll() {
                Object.keys(this.open).forEach((id) => this.cancel(id));
            },

            saveAt(event, id) {
                if (! this.open[id] || event.target.closest('button, a')) return;
                event.preventDefault();
                this.save([id]);
            },

            // These rows, or every open one. A row with nothing changed just closes.
            async save(ids = Object.keys(this.open)) {
                if (this.busy) return;
                const values = {};
                const mine = [];
                ids.forEach((id) => {
                    const dirty = changed(id);
                    if (! dirty.length) { delete this.open[id]; return; }
                    dirty.forEach((field) => {
                        const key = field.dataset.feature ? `[features][${field.dataset.feature}]` : `[${field.dataset.field}]`;
                        values[`variants[${id}]${key}`] = field.value;
                        if (Number(id) === own) {
                            mine.push([field.dataset.feature ? `global_features[${field.dataset.feature}]` : field.dataset.field, field.value]);
                        }
                    });
                });
                if (! Object.keys(values).length) return;

                this.busy = true;
                this.failed = false;
                let answered = false;
                const landed = (event) => {
                    answered = true;
                    if (! (event.detail.saved ?? []).includes(own)) return;
                    mine.forEach(([name, value]) => {
                        copyToForm(name, value);
                        // What the form believes it was shown (the live numbers).
                        copyToForm(`seen[${name}]`, value);
                    });
                };
                document.addEventListener('torgash:variants-saved', landed);
                try {
                    await htmx.ajax('PATCH', `${url}?cols=${box().dataset.cols}`, { target: '#product-variants', swap: 'outerHTML', values });
                } catch (e) { /* said below */ } finally {
                    document.removeEventListener('torgash:variants-saved', landed);
                    this.busy = false;
                    this.failed = ! answered;
                }
            },

            // A characteristic changed: its word in the name goes along
            // ("… 1 TB, black" → "… 2 TB, black"), in the field, before the eyes.
            reword(field) {
                const name = field.closest('tr').querySelector('[data-field="name"]');
                const before = field.dataset.word;
                const after = field.value === '' ? '' : (field.tagName === 'SELECT' ? field.selectedOptions[0].text.trim() : field.value.trim());
                field.dataset.firstWord ??= before;
                if (! after) return;
                field.dataset.word = after;
                if (! before || ! name) return;
                const word = new RegExp('(?<![\\p{L}\\p{N}])' + before.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '(?![\\p{L}\\p{N}])', 'iu');
                // "Black" written "black" inside a name: the new word follows suit.
                const lower = (text) => text.charAt(0) !== text.charAt(0).toUpperCase();
                name.value = name.value.replace(word, (found) => lower(found) && ! lower(before)
                    ? after.charAt(0).toLowerCase() + after.slice(1) : after);
            },

            sortBy(key) {
                if (this.sort.key !== key) this.sort = { key, dir: 'asc' };
                else if (this.sort.dir === 'asc') this.sort = { key, dir: 'desc' };
                else this.sort = { key: null, dir: 'asc' };
                this.arrange();
            },

            ariaSort(key) {
                if (this.sort.key !== key) return 'none';
                return this.sort.dir === 'asc' ? 'ascending' : 'descending';
            },

            // The card headings name runs of the usual order; sorted by a
            // column there are no such runs, so they step aside.
            arrange() {
                const body = box().querySelector('tbody');
                const heads = [...box().querySelectorAll('thead th')];
                const at = heads.findIndex((th) => th.dataset.head === this.sort.key);
                const sorted = this.sort.key !== null && at > 0;
                let rows = usual;
                if (sorted) {
                    const value = (tr) => tr.cells[at]?.dataset.sort ?? '';
                    const sign = this.sort.dir === 'asc' ? 1 : -1;
                    rows = usual.filter((tr) => tr.dataset.variant).sort((a, b) => {
                        const x = value(a);
                        const y = value(b);
                        if (x === '' || y === '') return (x === '') - (y === ''); // no answer: last either way
                        return sign * x.localeCompare(y, undefined, { numeric: true, sensitivity: 'base' });
                    });
                }
                usual.forEach((tr) => { if (! tr.dataset.variant) tr.hidden = sorted; });
                const standing = [...body.rows].filter((tr) => rows.includes(tr));
                if (rows.some((tr, i) => tr !== standing[i])) body.append(...rows);
            },
        };
    });
});
