import assert from 'node:assert/strict';
import { layoutTree } from './layout.js';

let seed = 7;
const rnd = () => ((seed = (seed * 1664525 + 1013904223) >>> 0) / 2 ** 32);
let uid = 0;
const mk = (children = []) => ({ id: ++uid, w: 200 + Math.floor(rnd() * 3) * 20, h: rnd() < 0.2 ? 130 : 96, children });
const flat = (k) => Array.from({ length: k }, () => mk());

function randomTree(total) {
    const root = mk(); const pool = [root]; let count = 1;
    while (count < total) {
        const p = pool[Math.floor(rnd() * Math.min(pool.length, 40))];
        const c = mk(); p.children.push(c); pool.push(c); count++;
        if (rnd() < 0.5) pool.push(pool.shift());
    }
    return root;
}
const scenarios = {
    small: () => mk([mk([mk(), mk()]), mk([mk()]), mk()]),
    large400: () => randomTree(400),
    hugeDept: () => mk([mk(flat(80)), mk([mk(), mk()]), mk()]),
    manySmall: () => mk(Array.from({ length: 40 }, () => mk(flat(2 + Math.floor(rnd() * 2))))),
    unbalanced: () => mk([mk(flat(30)), mk(flat(1)), mk(flat(12)), mk(flat(1)), mk(flat(3))]),
    deep10: () => { let n = mk(); const r = n; for (let i = 0; i < 9; i++) { const c = mk(); n.children.push(c, mk()); n = c; } return r; },
};
const OPTS = { gapX: 24, gapY: 48, leafGridThreshold: 4, padding: 24 };

function walk(n, f, depth = 0) { f(n, depth); (n.children || []).forEach((c) => walk(c, f, depth + 1)); }

console.log('scenario      nodes  width  height  aspect  util%  wrapped');
for (const [name, gen] of Object.entries(scenarios)) {
    const tree = gen();
    const res = layoutTree(tree, OPTS);
    const rtl = layoutTree(tree, { ...OPTS, rtl: true });
    const ids = []; walk(tree, (n) => ids.push(n.id));
    assert.equal(Object.keys(res.nodes).length, ids.length, name + ' all placed');
    assert.equal(res.edges.length, ids.length - 1, name + ' edge per child');

    const gridMembers = new Set(); const gridParents = new Set();
    walk(tree, (n) => {
        const k = n.children;
        if (k.length >= OPTS.leafGridThreshold && k.every((c) => !c.children.length)) { gridParents.add(n.id); k.forEach((c) => gridMembers.add(c.id)); }
    });

    const rects = ids.map((id) => res.nodes[id]);
    for (let i = 0; i < rects.length; i++) for (let j = i + 1; j < rects.length; j++) {
        const a = rects[i], b = rects[j];
        assert.ok(a.x + a.w <= b.x + 1e-6 || b.x + b.w <= a.x + 1e-6 || a.y + a.h <= b.y + 1e-6 || b.y + b.h <= a.y + 1e-6, `${name} overlap ${ids[i]} ${ids[j]}`);
    }
    // Sibling rows: order kept (y never goes back up, x increases within a row);
    // an unwrapped row has its parent centred over first/last child.
    let wrapped = 0;
    walk(tree, (n) => {
        if (!n.children.length || gridParents.has(n.id)) return;
        // Mixed teams pool 2+ leaves into a grid block placed after the managers.
        const leafCount = n.children.filter((c) => !c.children.length).length;
        const pooled = leafCount >= 2 && leafCount < n.children.length;
        if (pooled) n.children.filter((c) => !c.children.length).forEach((c) => gridMembers.add(c.id));
        const kids = n.children.filter((c) => !pooled || c.children.length).map((c) => res.nodes[c.id]);
        for (let i = 1; i < kids.length; i++) {
            assert.ok(kids[i].y >= kids[i - 1].y - 1e-6, `${name} row order ${n.id}`);
            if (Math.abs(kids[i].y - kids[i - 1].y) < 1e-6) assert.ok(kids[i].x > kids[i - 1].x, `${name} x order ${n.id}`);
        }
        const p = res.nodes[n.id], pc = p.x + p.w / 2;
        if (pooled) return;
        if (kids.every((k) => Math.abs(k.y - kids[0].y) < 1e-6)) {
            const f = kids[0], l = kids.at(-1);
            assert.ok(Math.abs((f.x + f.w / 2 + l.x + l.w / 2) / 2 - pc) < 1e-6, `${name} centred ${n.id}`);
        } else {
            wrapped++;
        }
    });

    // Every connector segment stays clear of every card's interior.
    const E = 0.5;
    for (const e of res.edges) {
        const pts = [...e.d.matchAll(/[ML](-?[\d.]+) (-?[\d.]+)/g)].map((m) => [+m[1], +m[2]]);
        assert.ok(Math.abs(pts[0][0] - (res.nodes[e.from].x + res.nodes[e.from].w / 2)) < 0.01, `${name} edge starts at parent centre`);
        for (let i = 1; i < pts.length; i++) {
            const [x1, y1] = pts[i - 1], [x2, y2] = pts[i];
            assert.ok(x1 === x2 || y1 === y2, `${name} orthogonal`);
            const sx0 = Math.min(x1, x2), sx1 = Math.max(x1, x2), sy0 = Math.min(y1, y2), sy1 = Math.max(y1, y2);
            for (const id of ids) {
                const r = res.nodes[id];
                const hit = sx1 > r.x + E && sx0 < r.x + r.w - E && sy1 > r.y + E && sy0 < r.y + r.h - E;
                assert.ok(!hit, `${name} edge ${e.from}->${e.to} crosses card ${id} seg ${[x1,y1,x2,y2]} rect ${JSON.stringify(r)} from ${JSON.stringify(res.nodes[e.from])} to ${JSON.stringify(res.nodes[e.to])}`);
            }
        }
    }
    ids.forEach((id) => {
        const a = res.nodes[id], b = rtl.nodes[id];
        assert.ok(Math.abs(a.x - (res.width - b.x - b.w)) < 1e-6 && a.y === b.y && res.width === rtl.width, `${name} mirror ${id}`);
    });
    const area = rects.reduce((s, r) => s + r.w * r.h, 0);
    console.log(`${name.padEnd(13)} ${String(ids.length).padStart(5)} ${String(Math.round(res.width)).padStart(6)} ${String(Math.round(res.height)).padStart(7)} ${(res.width / res.height).toFixed(2).padStart(7)} ${(100 * area / (res.width * res.height)).toFixed(1).padStart(6)} ${String(wrapped).padStart(8)}`);
}
const single = layoutTree({ id: 'a', w: 100, h: 50 });
assert.deepEqual(single.nodes.a, { x: 24, y: 24, w: 100, h: 50 });
assert.equal(layoutTree({ id: 'a', w: 100, h: 50, children: [{ id: 'b', w: 1, h: 1 }], collapsed: true }).edges.length, 0);
console.log('all assertions passed');
