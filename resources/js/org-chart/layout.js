/**
 * Tidy-tree layout for the org chart.
 *
 * layoutTree(root, opts) -> { nodes: {[id]: {x,y,w,h}}, edges: [{from,to,d}], width, height }
 *
 * Reingold-Tilford style: every subtree is laid out once, bottom-up, and carries
 * its outline as a list of horizontal slabs {t,b,l,r} (relative to its own top /
 * centre). Siblings are pushed together until their outlines are gapX apart, so a
 * small branch only takes its own width. Two extensions keep the canvas compact:
 *
 *  - Leaf grid: >= leafGridThreshold children that are all leaves hang in a grid
 *    beside a vertical spine on the parent's centre line. In a mixed team, 2+
 *    leaves are pooled into one grid block that sits in the row after the
 *    managers' subtrees (spine on its leading edge, a gutter bus per grid row).
 *  - Row wrapping: more than wrapChildrenOver non-leaf children whose packed row
 *    would be wider than maxRowWidth are split, in order, into balanced rows. A
 *    trunk runs down the parent's centre line; every row except the last is split
 *    around it so the trunk never crosses a card, and each row has its own bus.
 *    Later rows tuck up under the shallow parts of the rows above.
 *
 * Pure, deterministic, dependency-free.
 */
const DEFAULTS = {
    gapX: 24,
    gapY: 48,
    leafGridThreshold: 4,
    leafGridMaxCols: 4,
    leafGridGapX: 16,
    leafGridGapY: 16,
    wrapChildrenOver: 2, // only parents with more non-leaf children than this may wrap
    maxRowWidth: null, // null = auto per parent
    minRowWidth: 1600, // auto row width never goes below this
    widestFactor: 2, // ...nor below this multiple of the widest child subtree
    targetAspect: 2, // auto row width aims a wrapped block at roughly this width:height
    rtl: false,
    padding: 24,
};

export function layoutTree(root, options = {}) {
    const o = { ...DEFAULTS, ...options };
    const kidsOf = (n) => (n.collapsed || !n.children ? [] : n.children);
    const shift = (slabs, dx, dy) => slabs.map((s) => ({ t: s.t + dy, b: s.b + dy, l: s.l + dx, r: s.r + dx }));
    const minL = (slabs) => Math.min(...slabs.map((s) => s.l));
    const maxR = (slabs) => Math.max(...slabs.map((s) => s.r));
    const maxB = (slabs) => Math.max(...slabs.map((s) => s.b));

    /** Pack subtrees left to right; returns their offsets and the merged outline. */
    function packRow(subs) {
        const offs = [];
        const acc = [];
        subs.forEach((c, i) => {
            let off = 0;
            if (i > 0) {
                off = -Infinity;
                for (const a of acc) {
                    for (const b of c.slabs) {
                        if (a.t < b.b && b.t < a.b) off = Math.max(off, a.r - b.l + o.gapX);
                    }
                }
                if (off === -Infinity) off = maxR(acc) - minL(c.slabs) + o.gapX;
            }
            offs.push(off);
            acc.push(...shift(c.slabs, off, 0));
        });
        return { offs, slabs: acc };
    }

    /** Grid of leaf cards; columns start leafGridGapX right of a spine at x = 0. */
    function makeGrid(items) {
        const cols = Math.min(o.leafGridMaxCols, Math.ceil(Math.sqrt(items.length)));
        const colW = Array(cols).fill(0);
        const rowH = Array(Math.ceil(items.length / cols)).fill(0);
        items.forEach((k, i) => {
            colW[i % cols] = Math.max(colW[i % cols], k.w);
            rowH[Math.floor(i / cols)] = Math.max(rowH[Math.floor(i / cols)], k.h);
        });
        const colX = [];
        let x = o.leafGridGapX;
        colW.forEach((w) => { colX.push(x); x += w + o.leafGridGapX; });
        const rowY = [];
        let y = 0;
        rowH.forEach((h) => { rowY.push(y); y += h + o.leafGridGapY; });
        return { cols, colX, rowY, w: x - o.leafGridGapX, h: y - o.leafGridGapY };
    }

    /** Lay out one subtree relative to (node centre, node top). */
    function build(n, slotH = n.h) {
        const kids = kidsOf(n);
        const s = { n, kids: [], grid: null, rows: [], slabs: [{ t: 0, b: slotH, l: -n.w / 2, r: n.w / 2 }] };
        if (!kids.length) return s;

        // ---- Leaf grid: every child is a leaf ----
        if (kids.length >= o.leafGridThreshold && kids.every((k) => !kidsOf(k).length)) {
            const g = makeGrid(kids);
            g.top = slotH + o.gapY;
            s.grid = g;
            s.slabs.push({ t: slotH, b: g.top + g.h, l: -0.5, r: g.w });
            return s;
        }

        // ---- Rows of subtrees ----
        // Mixed team: the managers keep their own subtrees, and two or more
        // individual contributors are pooled into one compact grid block that
        // sits in the row like any other subtree (spine on its leading edge).
        const leaves = kids.filter((k) => !kidsOf(k).length);
        const pooled = leaves.length >= 2 && leaves.length < kids.length;
        const rowKids = pooled ? kids.filter((k) => kidsOf(k).length) : kids;
        const childSlot = Math.max(...kids.map((k) => k.h));
        const subs = rowKids.map((k) => build(k, childSlot));
        if (pooled) {
            const g = makeGrid(leaves);
            subs.push({ pool: { leaves, g }, slabs: [{ t: 0, b: g.h, l: 0, r: g.w }] });
        }
        const widths = subs.map((c) => maxR(c.slabs) - minL(c.slabs));
        const total = widths.reduce((a, w) => a + w, 0) + o.gapX * (subs.length - 1);

        let rowCount = 1;
        if (subs.length > o.wrapChildrenOver) {
            const avgH = subs.reduce((a, c) => a + maxB(c.slabs), 0) / subs.length + o.gapY;
            const maxRow = o.maxRowWidth
                ?? Math.max(o.minRowWidth, o.widestFactor * Math.max(...widths), Math.sqrt(total * avgH * o.targetAspect));
            rowCount = Math.min(subs.length, Math.ceil(total / maxRow));
        }

        // Balanced, order-keeping partition: each subtree goes to the row its
        // width midpoint falls in.
        const rows = Array.from({ length: rowCount }, () => []);
        let cum = 0;
        subs.forEach((c, i) => {
            const r = Math.min(rowCount - 1, Math.floor(((cum + widths[i] / 2) / (total + o.gapX)) * rowCount));
            rows[r].push(i);
            cum += widths[i] + o.gapX;
        });
        const filled = rows.filter((row) => row.length);

        let rowTop = slotH + o.gapY;
        let prevTop = rowTop;
        const placed = [];
        filled.forEach((idx, ri) => {
            const last = ri === filled.length - 1;
            const offs = new Array(idx.length);
            let rowSlabs = [];

            if (last) {
                // Trunk ends at this bus: centre the row under the parent.
                const p = packRow(idx.map((i) => subs[i]));
                const mid = (p.offs[0] + p.offs[p.offs.length - 1]) / 2;
                p.offs.forEach((off, j) => { offs[j] = off - mid; });
                rowSlabs = shift(p.slabs, -mid, 0);
            } else {
                // Trunk passes through: split the row around it, as evenly as possible.
                let split = 0, best = Infinity, left = 0;
                const rowW = idx.reduce((a, i) => a + widths[i], 0);
                for (let j = 0; j <= idx.length; j++) {
                    const diff = Math.abs(left - (rowW - left));
                    if (diff < best) { best = diff; split = j; }
                    if (j < idx.length) left += widths[idx[j]];
                }
                const L = idx.slice(0, split), R = idx.slice(split);
                if (L.length) {
                    const p = packRow(L.map((i) => subs[i]));
                    const dx = -o.gapX / 2 - maxR(p.slabs);
                    p.offs.forEach((off, j) => { offs[j] = off + dx; });
                    rowSlabs.push(...shift(p.slabs, dx, 0));
                }
                if (R.length) {
                    const p = packRow(R.map((i) => subs[i]));
                    const dx = o.gapX / 2 - minL(p.slabs);
                    p.offs.forEach((off, j) => { offs[split + j] = off + dx; });
                    rowSlabs.push(...shift(p.slabs, dx, 0));
                }
            }

            // The bus band above the row belongs to the row's outline, so nothing
            // can be packed across the connectors.
            const firstC = offs[0], lastC = offs[offs.length - 1];
            rowSlabs.push({ t: -o.gapY, b: 0, l: Math.min(0, firstC) - 0.5, r: Math.max(0, lastC) + 0.5 });

            if (ri > 0) {
                // Later rows tuck up under the shallow parts of the rows above
                // instead of starting below the deepest one, but always read
                // below the previous row.
                rowTop = prevTop + childSlot + o.gapY;
                for (const a of placed) {
                    for (const b of rowSlabs) {
                        if (a.l - o.gapX / 2 < b.r + o.gapX / 2 && b.l - o.gapX / 2 < a.r + o.gapX / 2) {
                            rowTop = Math.max(rowTop, a.b + o.gapY / 2 - b.t);
                        }
                    }
                }
            }
            prevTop = rowTop;
            placed.push(...shift(rowSlabs, 0, rowTop));
            idx.forEach((i, j) => s.kids.push({ s: subs[i], dx: offs[j], dy: rowTop }));
            s.rows.push({ top: rowTop, from: s.kids.length - idx.length, to: s.kids.length });
        });

        s.slabs.push(...placed);
        if (filled.length > 1) {
            // Trunk down the parent's centre line to the last row's bus.
            s.slabs.push({ t: slotH, b: prevTop - o.gapY / 2, l: -0.5, r: 0.5 });
        }
        return s;
    }

    const tree = build(root);

    /** Drop zero-length steps so every path is a clean orthogonal polyline. */
    const dedupe = (pts) => pts.filter((p, i) => i === 0 || p[0] !== pts[i - 1][0] || p[1] !== pts[i - 1][1]);

    // ---- Absolute placement + edge point lists ----
    const nodes = {};
    const raw = [];
    (function place(s, cx, top) {
        const n = s.n;
        nodes[n.id] = { x: cx - n.w / 2, y: top, w: n.w, h: n.h };
        const py = top + n.h;

        /** Cards of a leaf grid whose spine is at x = sx and first row at y = gy. */
        const placeGrid = (g, items, sx, gy, trunk) => {
            items.forEach((k, i) => {
                const row = Math.floor(i / g.cols);
                const kx = sx + g.colX[i % g.cols];
                const ky = gy + g.rowY[row];
                nodes[k.id] = { x: kx, y: ky, w: k.w, h: k.h };
                const kc = kx + k.w / 2;
                // Row 0 drops straight off the bus above the block; later rows
                // run down the spine and along the gutter above their row.
                const rowBus = ky - (row === 0 ? o.gapY : o.leafGridGapY) / 2;
                const pts = row === 0 && trunk.length > 1
                    ? [...trunk.slice(0, -1), [kc, rowBus], [kc, ky]]
                    : [...trunk, [sx, rowBus], [kc, rowBus], [kc, ky]];
                raw.push({ from: n.id, to: k.id, pts: dedupe(pts) });
            });
        };

        if (s.grid) {
            placeGrid(s.grid, kidsOf(n), cx, top + s.grid.top, [[cx, py]]);
            return;
        }

        s.rows.forEach((row) => {
            const busY = top + row.top - o.gapY / 2;
            for (let i = row.from; i < row.to; i++) {
                const c = s.kids[i];
                const kx = cx + c.dx;
                if (c.s.pool) {
                    placeGrid(c.s.pool.g, c.s.pool.leaves, kx, top + c.dy, [[cx, py], [cx, busY], [kx, busY]]);
                    continue;
                }
                raw.push({ from: n.id, to: c.s.n.id, pts: [[cx, py], [cx, busY], [kx, busY], [kx, top + c.dy]] });
                place(c.s, kx, top + c.dy);
            }
        });
    })(tree, 0, 0);

    // ---- Normalise to padding, mirror for RTL ----
    let minX = Infinity, maxX = -Infinity, maxY = 0;
    for (const id in nodes) {
        const r = nodes[id];
        minX = Math.min(minX, r.x);
        maxX = Math.max(maxX, r.x + r.w);
        maxY = Math.max(maxY, r.y + r.h);
    }
    const dx = o.padding - minX;
    const width = maxX - minX + o.padding * 2;
    const height = maxY + o.padding * 2;
    const fx = (x) => (o.rtl ? width - (x + dx) : x + dx);
    for (const id in nodes) {
        const r = nodes[id];
        r.x = o.rtl ? width - (r.x + dx) - r.w : r.x + dx;
        r.y += o.padding;
    }
    const edges = raw.map((e) => ({
        from: e.from,
        to: e.to,
        d: e.pts.map(([x, y], i) => `${i ? 'L' : 'M'}${+fx(x).toFixed(2)} ${+(y + o.padding).toFixed(2)}`).join(' '),
    }));

    return { nodes, edges, width, height };
}
