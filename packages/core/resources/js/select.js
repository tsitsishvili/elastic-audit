/*
 * Upgrades a native <select> (x-ref="native") to a styled listbox with an optional search box.
 * The native control stays in the form and keeps its own handlers: choosing an option sets its
 * value and fires `change`, so x-model, onchange and form submission work as they did before.
 */
export default (searchable = false) => ({
    searchable,
    ready: false,
    open: false,
    items: [],
    value: '',
    label: '',
    query: '',
    active: 0,
    position: {},
    typed: '',
    typedAt: 0,

    init() {
        const native = this.$refs.native;
        const label = native.labels?.[0];

        this.items = [...native.options].map((option) => ({
            value: option.value,
            label: option.textContent.trim(),
            disabled: option.disabled,
        }));
        // A wrapping <label> also contains this component's own text, so read its caption only.
        this.label = ((label?.contains(native) ? label.querySelector('span') : label)?.textContent
            ?? native.getAttribute('aria-label') ?? '').trim();
        this.sync();
        this.ready = true;

        this.$watch('query', () => { this.active = 0; });

        // The browser restores form values on back/forward without firing `change`.
        window.addEventListener('pageshow', () => this.sync());
        // Follow the button rather than close: on a phone the keyboard opening for the search box is a resize.
        this.reposition = (event) => {
            if (event.type !== 'scroll' || ! this.$refs.popover.contains(event.target)) {
                this.place();
            }
        };
    },

    sync() {
        this.value = this.$refs.native.value;
    },

    get selectedLabel() {
        return this.items.find((item) => item.value === this.value)?.label ?? '';
    },

    get filtered() {
        const query = this.query.trim().toLowerCase();

        return query === '' ? this.items : this.items.filter((item) => item.label.toLowerCase().includes(query));
    },

    get listId() {
        return this.$id('ea-listbox');
    },

    get activeId() {
        return this.open && this.filtered[this.active] ? `${this.listId}-${this.active}` : null;
    },

    toggle() {
        this.open ? this.close(true) : this.show();
    },

    show() {
        this.query = '';
        this.active = Math.max(0, this.items.findIndex((item) => item.value === this.value));
        this.place();
        this.open = true;
        window.addEventListener('scroll', this.reposition, true);
        window.addEventListener('resize', this.reposition);

        this.$nextTick(() => {
            (this.searchable ? this.$refs.search : this.$refs.list).focus({ preventScroll: true });
            this.reveal();
        });
    },

    close(focusTrigger = false) {
        if (! this.open) {
            return;
        }

        this.open = false;
        window.removeEventListener('scroll', this.reposition, true);
        window.removeEventListener('resize', this.reposition);

        if (focusTrigger) {
            this.$refs.trigger.focus({ preventScroll: true });
        }
    },

    // Fixed to the viewport, so a panel with clipped overflow (a table card) cannot cut the list off.
    place() {
        const box = this.$refs.trigger.getBoundingClientRect();
        const below = window.innerHeight - box.bottom;
        const up = below < 320 && box.top > below;
        const width = Math.max(box.width, 176);
        // A list wider than its button grows toward the middle of the page, not past the button's outer edge.
        const start = box.left + box.width / 2 > window.innerWidth / 2 ? box.right - width : box.left;
        const left = Math.max(8, Math.min(start, window.innerWidth - width - 8));

        // An object, not a string: Alpine then sets these properties only and leaves x-show's `display` alone.
        this.position = {
            left: `${left}px`,
            minWidth: `${width}px`,
            top: up ? 'auto' : `${box.bottom + 6}px`,
            bottom: up ? `${window.innerHeight - box.top + 6}px` : 'auto',
        };
    },

    reveal() {
        document.getElementById(this.activeId)?.scrollIntoView({ block: 'nearest' });
    },

    move(step) {
        const count = this.filtered.length;

        if (count === 0) {
            return;
        }

        this.active = (this.active + step + count) % count;
        this.$nextTick(() => this.reveal());
    },

    choose(item) {
        if (! item || item.disabled) {
            return;
        }

        const native = this.$refs.native;

        if (native.value !== item.value) {
            native.value = item.value;
            this.sync();
            native.dispatchEvent(new Event('change', { bubbles: true }));
        }

        this.close(true);
    },

    onKey(event) {
        const inSearch = event.target === this.$refs.search;

        switch (event.key) {
            case 'ArrowDown': event.preventDefault(); this.move(1); break;
            case 'ArrowUp': event.preventDefault(); this.move(-1); break;
            case 'Home': if (! inSearch) { event.preventDefault(); this.active = 0; this.reveal(); } break;
            case 'End': if (! inSearch) { event.preventDefault(); this.active = this.filtered.length - 1; this.reveal(); } break;
            // Never let Enter reach the form: it would submit the filters instead of picking the option.
            case 'Enter': event.preventDefault(); this.choose(this.filtered[this.active]); break;
            case ' ': if (! inSearch) { event.preventDefault(); this.choose(this.filtered[this.active]); } break;
            case 'Escape': event.preventDefault(); event.stopPropagation(); this.close(true); break;
            case 'Tab': this.close(); break;
            default: if (! inSearch) { this.typeahead(event); }
        }
    },

    // What a native select does without a search box: typing jumps to the option that starts with it.
    typeahead(event) {
        if (event.key.length !== 1 || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }

        this.typed = (event.timeStamp - this.typedAt > 600 ? '' : this.typed) + event.key.toLowerCase();
        this.typedAt = event.timeStamp;

        const index = this.items.findIndex((item) => item.label.toLowerCase().startsWith(this.typed));

        if (index !== -1) {
            this.active = index;
            this.$nextTick(() => this.reveal());
        }
    },
});
