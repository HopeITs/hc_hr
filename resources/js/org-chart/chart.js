/**
 * Org chart canvas (Alpine). The server sends the reporting tree as nested
 * JSON (OrgChart::chartPayload()); positions come from layoutTree() in
 * layout.js — nothing here is a fixed coordinate.
 *
 *   x-data="orgChart({ payload, rtl, density, labels })"
 *
 * Responsibilities: size each node from its content, lay the tree out, draw
 * cards and connector paths, pan / zoom (wheel, drag, pinch, buttons), fit to
 * screen, expand / collapse branches, search + focus, selection.
 */
import { layoutTree } from './layout.js';

const MIN_SCALE = 0.25;
const MAX_SCALE = 1.6;
/** Below this the cards stop being readable: fit stops shrinking and the user pans. */
const READABLE_SCALE = 0.55;
const MAX_STACK = 4;

const SIZES = {
    comfortable: { w: 224, row: 72, gap: 6, gapX: 28, gapY: 64 },
    compact: { w: 184, row: 56, gap: 4, gapX: 20, gapY: 52 },
};

const fold = (text) => String(text ?? '').toLocaleLowerCase().normalize('NFKD').replace(/[ً-ٰٟ̀-ͯ]/g, '');

document.addEventListener('alpine:init', () => {
    window.Alpine.data('orgChart', (config) => ({
        payload: config.payload,
        rtl: !!config.rtl,
        labels: config.labels || {},
        size: SIZES[config.density] || SIZES.comfortable,

        scale: 1,
        tx: 0,
        ty: 0,
        vw: 0,
        vh: 0,
        width: 0,
        height: 0,
        nodes: [],
        edges: [],

        collapsed: {},
        more: {},
        selected: null,
        query: '',
        matches: [],
        matchIndex: 0,
        started: false,
        animate: false,
        dragging: false,

        _byId: {},
        _parent: {},
        _pointers: new Map(),
        _pinch: null,
        _drag: null,
        _timer: null,

        init() {
            // Phones get the nested list instead: no layout, no cards in the DOM.
            this.mq = window.matchMedia('(min-width: 768px)');
            this._start = () => {
                if (this.started || !this.payload || !this.mq.matches) return;
                this.started = true;
                this.index(this.payload, null, 0);
                this.measure();
                this.relayout();
                this.$nextTick(() => {
                    this.fit();
                    // Transitions only after the first paint, or the chart flies in.
                    requestAnimationFrame(() => { this.animate = true; });
                });
                this._ro = new ResizeObserver(() => this.measure());
                this._ro.observe(this.$refs.viewport);
            };
            this._start();
            this.mq.addEventListener('change', this._start);
        },

        destroy() {
            this.mq?.removeEventListener('change', this._start);
            this._ro?.disconnect();
            clearTimeout(this._timer);
        },

        // ---------------------------------------------------------- data

        index(node, parent, depth) {
            node.depth = depth;
            this._byId[node.id] = node;
            this._parent[node.id] = parent;
            // The root and the managerial row open; anything deeper starts closed.
            if (node.children.length && depth >= 2) this.collapsed[node.id] = true;
            node.children.forEach((child) => this.index(child, node.id, depth + 1));
        },

        rowsOf(node) {
            const rows = [];
            const open = this.more[node.id];
            const shown = open ? node.holders : node.holders.slice(0, MAX_STACK);
            shown.forEach((holder) => rows.push({ kind: 'person', holder }));
            if (!open && node.holders.length > MAX_STACK) {
                rows.push({ kind: 'more', count: node.holders.length - MAX_STACK });
            }
            if (node.vacancies > 0 || node.holders.length === 0) {
                rows.push({ kind: 'vacant', count: Math.max(1, node.vacancies) });
            }
            return rows;
        },

        boxOf(node) {
            const rows = this.rowsOf(node);
            const { row, gap } = this.size;
            const h = rows.reduce((sum, r) => sum + (r.kind === 'more' ? 32 : row), 0) + gap * (rows.length - 1);
            return { rows, w: this.size.w, h };
        },

        /** Branches the search needs open: every ancestor of a match. */
        forcedOpen() {
            const open = new Set();
            this.matches.forEach((id) => {
                for (let p = this._parent[id]; p; p = this._parent[p]) open.add(p);
            });
            return open;
        },

        relayout() {
            const forced = this.forcedOpen();
            const build = (node) => {
                const box = this.boxOf(node);
                node._rows = box.rows;
                return {
                    id: node.id,
                    w: box.w,
                    h: box.h,
                    collapsed: !!this.collapsed[node.id] && !forced.has(node.id),
                    children: node.children.map(build),
                };
            };

            const result = layoutTree(build(this.payload), {
                gapX: this.size.gapX,
                gapY: this.size.gapY,
                leafGridThreshold: 4,
                leafGridMaxCols: 4,
                leafGridGapX: 16,
                leafGridGapY: 16,
                rtl: this.rtl,
                padding: 32,
            });

            this.width = result.width;
            this.height = result.height;
            this.edges = result.edges.map((e) => ({ ...e, key: `${e.from}>${e.to}` }));
            this.nodes = Object.entries(result.nodes).map(([id, box]) => {
                const node = this._byId[id];
                return { id, ...box, data: node, rows: node._rows, open: !(this.collapsed[id] && !forced.has(id)) };
            });
        },

        // ---------------------------------------------------- viewport

        measure() {
            const rect = this.$refs.viewport.getBoundingClientRect();
            this.vw = rect.width;
            this.vh = rect.height;
        },

        transform() {
            return `translate3d(${this.tx}px, ${this.ty}px, 0) scale(${this.scale})`;
        },

        clamp(value) {
            return Math.min(MAX_SCALE, Math.max(MIN_SCALE, value));
        },

        /** Fit the whole chart; if that would be unreadably small, stay readable and start at the root. */
        fit() {
            if (!this.started) return;
            this.measure();
            if (!this.width || !this.vw) return;
            const fitScale = Math.min(this.vw / this.width, this.vh / this.height, 1);
            this.scale = this.clamp(Math.max(fitScale, READABLE_SCALE));
            const root = this.nodes.find((n) => n.id === this.payload.id);
            if (fitScale >= READABLE_SCALE) {
                this.tx = (this.vw - this.width * this.scale) / 2;
                this.ty = Math.max(8, (this.vh - this.height * this.scale) / 2);
            } else {
                this.tx = this.vw / 2 - (root.x + root.w / 2) * this.scale;
                this.ty = 16 - root.y * this.scale;
            }
        },

        reset() {
            this.scale = 1;
            const root = this.nodes.find((n) => n.id === this.payload.id);
            this.tx = this.vw / 2 - (root.x + root.w / 2);
            this.ty = 16 - root.y;
        },

        zoomAt(cx, cy, next) {
            next = this.clamp(next);
            const ratio = next / this.scale;
            this.tx = cx - (cx - this.tx) * ratio;
            this.ty = cy - (cy - this.ty) * ratio;
            this.scale = next;
        },

        zoomBy(factor) {
            this.zoomAt(this.vw / 2, this.vh / 2, this.scale * factor);
        },

        /** Centre a node in the viewport, zooming in to a readable size if needed. */
        focusNode(id, minScale = 0.9) {
            const n = this.nodes.find((x) => x.id === id);
            if (!n) return;
            this.measure();
            this.scale = this.clamp(Math.max(this.scale, minScale));
            this.tx = this.vw / 2 - (n.x + n.w / 2) * this.scale;
            this.ty = this.vh / 2 - (n.y + n.h / 2) * this.scale;
        },

        local(event) {
            const rect = this.$refs.viewport.getBoundingClientRect();
            return [event.clientX - rect.left, event.clientY - rect.top];
        },

        onWheel(event) {
            if (event.ctrlKey || event.metaKey) {
                const [x, y] = this.local(event);
                this.zoomAt(x, y, this.scale * Math.exp(-event.deltaY * 0.01));
                return;
            }
            const unit = event.deltaMode === 1 ? 16 : 1;
            this.tx -= event.deltaX * unit;
            this.ty -= event.deltaY * unit;
        },

        onPointerDown(event) {
            if (event.pointerType === 'mouse' && event.button !== 0) return;
            if (event.target.closest('[data-no-pan]')) return;
            this._pointers.set(event.pointerId, [event.clientX, event.clientY]);
            if (this._pointers.size === 2) {
                const [a, b] = [...this._pointers.values()];
                this._pinch = { dist: Math.hypot(a[0] - b[0], a[1] - b[1]), scale: this.scale };
                this._drag = null;
            } else if (this._pointers.size === 1) {
                this._drag = { x: event.clientX, y: event.clientY, moved: false, id: event.pointerId };
            }
        },

        onPointerMove(event) {
            if (!this._pointers.has(event.pointerId)) return;
            this._pointers.set(event.pointerId, [event.clientX, event.clientY]);

            if (this._pinch && this._pointers.size === 2) {
                const [a, b] = [...this._pointers.values()];
                const rect = this.$refs.viewport.getBoundingClientRect();
                const cx = (a[0] + b[0]) / 2 - rect.left;
                const cy = (a[1] + b[1]) / 2 - rect.top;
                this.zoomAt(cx, cy, this._pinch.scale * (Math.hypot(a[0] - b[0], a[1] - b[1]) / this._pinch.dist));
                return;
            }

            const drag = this._drag;
            if (!drag) return;
            const dx = event.clientX - drag.x;
            const dy = event.clientY - drag.y;
            if (!drag.moved && Math.hypot(dx, dy) < 5) return;
            if (!drag.moved) {
                drag.moved = true;
                this.dragging = true;
                this.$refs.viewport.setPointerCapture(event.pointerId);
            }
            this.tx += dx;
            this.ty += dy;
            drag.x = event.clientX;
            drag.y = event.clientY;
        },

        onPointerUp(event) {
            const drag = this._drag;
            this._pointers.delete(event.pointerId);
            if (this._pointers.size < 2) this._pinch = null;
            if (drag && drag.id === event.pointerId) {
                this._drag = null;
                this.dragging = false;
                // A press on empty canvas (no drag) clears the selection.
                if (!drag.moved && !event.target.closest('[data-org-card]')) this.selected = null;
            }
        },

        // ------------------------------------------------- interaction

        toggle(id) {
            this.collapsed[id] = !this.collapsed[id];
            this.relayout();
        },

        setAll(open) {
            Object.values(this._byId).forEach((node) => {
                if (node.children.length) this.collapsed[node.id] = !open;
            });
            // The root stays open so the chart never collapses to a single card.
            this.collapsed[this.payload.id] = false;
            this.relayout();
            this.$nextTick(() => this.fit());
        },

        showMore(id) {
            this.more[id] = true;
            this.relayout();
        },

        openProfile(holder, node) {
            this.selected = node.id;
            window.dispatchEvent(new CustomEvent('open-profile', { detail: { employeeId: holder.employeeId } }));
        },

        // Selection path: the connector chain from the selected card up to the root.
        pathIds() {
            const ids = new Set();
            for (let id = this.selected; id; id = this._parent[id]) ids.add(id);
            return ids;
        },

        // One path per state: an x-for <template> inside <svg> is not a real
        // HTMLTemplateElement, so Alpine cannot diff it on re-layout.
        edgesPath(active) {
            const ids = this.selected ? this.pathIds() : null;
            return this.edges
                .filter((e) => (ids ? ids.has(e.to) : false) === active)
                .map((e) => e.d)
                .join(' ');
        },

        // ------------------------------------------------------ search

        search() {
            clearTimeout(this._timer);
            this._timer = setTimeout(() => this.runSearch(), 200);
        },

        runSearch() {
            const q = fold(this.query.trim());
            this.matches = [];
            this.matchIndex = 0;
            if (q && this.started) {
                const walk = (node) => {
                    const hay = fold([node.title, node.programName, node.cityName, node.department, ...node.holders.map((h) => h.name)].join(' '));
                    if (hay.includes(q)) this.matches.push(node.id);
                    node.children.forEach(walk);
                };
                walk(this.payload);
            }
            if (this.started) {
                this.relayout();
                if (this.matches.length) this.$nextTick(() => this.goToMatch(0));
            }
            const list = document.getElementById('org-tree-list');
            if (list) this.filterList(list);
        },

        goToMatch(index) {
            if (!this.matches.length) return;
            this.matchIndex = (index + this.matches.length) % this.matches.length;
            const id = this.matches[this.matchIndex];
            this.selected = id;
            this.focusNode(id);
        },

        clearSearch() {
            this.query = '';
            this.runSearch();
        },

        unit(node) {
            return [node.cityName, node.programName].filter(Boolean).join(' · ');
        },

        isMatch(id) {
            return this.matches.includes(id);
        },

        dimmed(id) {
            return this.matches.length > 0 && !this.matches.includes(id);
        },

        // ------------------------------------------------------ mobile list

        /** Mobile list search: show matching rows, open their ancestors, hide the rest. */
        filterList(root) {
            const q = fold(this.query.trim());
            root.querySelectorAll('[data-org-item]').forEach((el) => {
                const own = fold(el.dataset.orgText || '');
                const hit = q !== '' && own.includes(q);
                el.dataset.orgHit = hit ? '1' : '';
            });
            root.querySelectorAll('[data-org-item]').forEach((el) => {
                const inside = q === '' || el.dataset.orgHit === '1' || el.querySelector('[data-org-hit="1"]');
                el.hidden = !inside;
                if (q !== '' && inside && el.tagName === 'DETAILS') el.open = true;
            });
        },
    }));
});
