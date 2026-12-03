/* Route preview connectors over the existing engine layout. */
const DiagramConnectors = (() => {
    const clearance = 12;
    const endId = 2147483647;
    const sides = [[1, 0], [0, -1], [-1, 0], [0, 1]];
    const svgNamespace = 'http://www.w3.org/2000/svg';

    function ports(box) {
        const x = (box.left + box.right) / 2;
        const y = (box.top + box.bottom) / 2;
        return [[box.right, y], [x, box.top], [box.left, y], [x, box.bottom]];
    }

    function intersects(a, b, box) {
        if (a[0] === b[0]) {
            return a[0] > box.left && a[0] < box.right
                && Math.max(a[1], b[1]) > box.top && Math.min(a[1], b[1]) < box.bottom;
        }
        return a[1] > box.top && a[1] < box.bottom
            && Math.max(a[0], b[0]) > box.left && Math.min(a[0], b[0]) < box.right;
    }

    function segments(points) {
        return points.slice(1).map((point, index) => [points[index], point]);
    }

    function conflicts(path, otherSegments) {
        let overlap = 0;
        const crossings = new Set();
        for (const [p, q] of segments(path)) {
            const vertical = p[0] === q[0];
            for (const [r, s] of otherSegments) {
                if (vertical === (r[0] === s[0])) {
                    const axis = vertical ? 1 : 0;
                    if (Math.abs(p[1 - axis] - r[1 - axis]) < 2) {
                        overlap += Math.max(0,
                            Math.min(Math.max(p[axis], q[axis]), Math.max(r[axis], s[axis]))
                            - Math.max(Math.min(p[axis], q[axis]), Math.min(r[axis], s[axis])));
                    }
                    continue;
                }
                const [v, w, h, j] = vertical ? [p, q, r, s] : [r, s, p, q];
                if (v[0] >= Math.min(h[0], j[0]) && v[0] <= Math.max(h[0], j[0])
                    && h[1] >= Math.min(v[1], w[1]) && h[1] <= Math.max(v[1], w[1])) {
                    crossings.add(v[0] + ',' + h[1]);
                }
            }
        }
        return [overlap, crossings.size];
    }

    function isBetter(candidate, incumbent) {
        const difference = candidate.findIndex((value, index) => value !== incumbent[index]);
        return difference !== -1 && candidate[difference] < incumbent[difference];
    }

    function route(from, to, boxes, reserved, previousRoutes, detour) {
        const obstacles = boxes.map(box => ({
            left: box.left - 4, right: box.right + 4, top: box.top - 4, bottom: box.bottom + 4
        }));
        const xs = new Set();
        const ys = new Set();
        for (const box of obstacles) {
            xs.add(Math.max(2, box.left - clearance));
            xs.add(box.right + clearance);
            ys.add(Math.max(2, box.top - clearance));
            ys.add(box.bottom + clearance);
        }
        for (const [a, b] of previousRoutes) {
            if (a[0] === b[0]) {
                xs.add(Math.max(2, a[0] - 8));
                xs.add(a[0] + 8);
            } else {
                ys.add(Math.max(2, a[1] - 8));
                ys.add(a[1] + 8);
            }
        }
        let best = null;
        let bestScore = [Infinity, Infinity, Infinity, Infinity, Infinity];
        ports(from).forEach((start, exit) => {
            ports(to).forEach((end, entry) => {
                if (from === to && entry === exit) { return; }
                const a = start.map((value, axis) => value + 8 * sides[exit][axis]);
                const b = end.map((value, axis) => value + 8 * sides[entry][axis]);
                function consider(middle) {
                    const points = [start, a, ...middle, b, end].filter((point, index, all) =>
                        !index || point[0] !== all[index - 1][0] || point[1] !== all[index - 1][1]);
                    let length = 0;
                    let bends = 0;
                    for (let index = 1; index < points.length; index++) {
                        const p = points[index - 1];
                        const q = points[index];
                        if (q[0] < 2 || q[1] < 2) { return; }
                        length += Math.abs(q[0] - p[0]) + Math.abs(q[1] - p[1]);
                        const previous = points[index - 2];
                        if (previous) {
                            if ((p[0] - previous[0]) * (q[0] - p[0]) < 0
                                || (p[1] - previous[1]) * (q[1] - p[1]) < 0) { return; }
                            if ((p[0] === q[0]) !== (previous[0] === p[0])) { bends++; }
                        }
                    }
                    const shape = [bends, Number(reserved.has(exit)) + Number(detour && exit % 2 === 0), length];
                    if (!isBetter([0, 0, ...shape], bestScore)) { return; }
                    for (let index = 1; index < points.length; index++) {
                        if (obstacles.some((box, boxIndex) => {
                            if (index === 1 && boxes[boxIndex] === from) { return false; }
                            if (index === points.length - 1 && boxes[boxIndex] === to) { return false; }
                            return intersects(points[index - 1], points[index], box);
                        })) { return; }
                    }
                    const score = [...conflicts(points, previousRoutes), ...shape];
                    if (!isBetter(score, bestScore)) { return; }
                    bestScore = score;
                    best = {points, exit, bends, length};
                }
                consider([[a[0], b[1]]]);
                consider([[b[0], a[1]]]);
                for (const x of xs) { consider([[x, a[1]], [x, b[1]]]); }
                for (const y of ys) { consider([[a[0], y], [b[0], y]]); }
            });
        });
        return best;
    }

    function svgElement(name, attributes) {
        const element = document.createElementNS(svgNamespace, name);
        for (const [key, value] of Object.entries(attributes)) { element.setAttribute(key, value); }
        return element;
    }

    function measure(chart) {
        const bounds = chart.getBoundingClientRect();
        const boxes = new Map();
        for (const node of chart.querySelectorAll('.process-box')) {
            const rect = node.getBoundingClientRect();
            const x = chart.scrollLeft - bounds.left - chart.clientLeft;
            const y = chart.scrollTop - bounds.top - chart.clientTop;
            boxes.set(Number(node.id.slice(4)), {
                left: rect.left + x, right: rect.right + x, top: rect.top + y, bottom: rect.bottom + y
            });
        }
        return boxes;
    }

    function arrange(chart, boxes, edges, branches, firstBranchRow, customCells, firstRow) {
        const outgoing = new Map();
        for (const {from, to} of edges.values()) {
            if (!outgoing.has(from)) { outgoing.set(from, []); }
            outgoing.get(from).push(to);
        }
        const occupied = new Set();
        const cells = new Map();
        const pending = [{id: 0, column: 0, row: 0}];
        for (let index = 0; index < pending.length; index++) {
            let {id, column, row} = pending[index];
            while (boxes.has(id) && !cells.has(id)) {
                if (id === endId) {
                    row = 0;
                    while (occupied.has(column + ',0')) { column++; }
                }
                let offset = 0;
                while (occupied.has(column + ',' + row)) {
                    offset++;
                    row += firstBranchRow * (offset % 2 ? offset : -offset);
                }
                cells.set(id, {column, row});
                occupied.add(column + ',' + row);
                const targets = outgoing.get(id) ?? [];
                const [yes, no] = branches.get(id) ?? [];
                const main = targets.includes(yes) ? yes : targets.find(target => target !== no);
                for (const target of targets) {
                    if (target !== main && !cells.has(target)) {
                        pending.push({id: target, column, row: row + firstBranchRow});
                    }
                }
                id = main;
                column++;
            }
        }
        const columnWidth = Math.max(...[...boxes.values()].map(box => box.right - box.left)) + 64;
        const rowHeight = Math.max(...[...boxes.values()].map(box => box.bottom - box.top)) + 64;
        if (customCells?.size) {
            occupied.clear();
            const placed = new Map();
            const orderedCells = [...customCells].sort(([a], [b]) =>
                Number(b === 0 || b === endId) - Number(a === 0 || a === endId));
            for (const [id, savedCell] of orderedCells) {
                const cell = id === 0 ? {column: savedCell.column, row: 0} : savedCell;
                const key = cell.column + ',' + cell.row;
                if (!cells.has(id) || occupied.has(key)) { continue; }
                placed.set(id, cell);
                occupied.add(key);
            }
            for (const [id, cell] of cells) {
                if (placed.has(id)) { continue; }
                let {column, row} = cell;
                while (occupied.has(column + ',' + row)) {
                    if (id === 0 || id === endId) { column++; }
                    else { row++; }
                }
                occupied.add(column + ',' + row);
                placed.set(id, {column, row});
            }
            return position(placed);
        }
        return position(cells);

        function position(gridCells) {
            const topRow = Math.min(firstRow, ...[...gridCells.values()].map(cell => cell.row));
            const positions = new Map();
            for (const element of chart.querySelectorAll('.process-box')) {
                const id = Number(element.id.slice(4));
                const cell = gridCells.get(id);
                if (!cell) { continue; }
                const box = boxes.get(id);
                const x = (cell.column + .5) * columnWidth;
                const y = (cell.row - topRow + .5) * rowHeight;
                positions.set(element, [
                    parseFloat(element.style.left) + x - (box.left + box.right) / 2,
                    parseFloat(element.style.top) + y - (box.top + box.bottom) / 2
                ]);
            }
            return {cells: gridCells, positions, columnWidth, rowHeight, topRow};
        }
    }

    function draw(chart, nodes, autoArrange = false, customCells, firstRow = -2) {
        const originalBoxes = measure(chart);
        if (!originalBoxes.size || !chart.clientWidth) { return; }

        const branches = new Map();
        for (const node of nodes) {
            if (Number(node.is_gateway) !== 1) { continue; }
            branches.set(Number(node.id), [Number(node.next_activity_id), Number(node.next_activity_id_on_false)]);
        }
        const edges = new Map();
        for (const element of chart.querySelectorAll('[id^="link"]')) {
            const match = /^link(?:arr_)?(\d+)_(\d+)_[12]$/.exec(element.id);
            if (!match) { continue; }
            const [, from, to] = match;
            const key = from + '_' + to;
            if (!edges.has(key)) { edges.set(key, {from: Number(from), to: Number(to), segments: []}); }
            edges.get(key).segments.push(element);
        }
        const svg = svgElement('svg', {class: 'preview-connectors', 'aria-hidden': 'true'});
        function chooseRoute(routes, edge, boxes, obstacles, cells) {
            const {from, to} = edge;
            if (!boxes.has(from) || !boxes.has(to)) { return; }
            const reserved = new Set();
            const otherSegments = [];
            for (const [otherEdge, {points, exit}] of routes) {
                if (otherEdge === edge) { continue; }
                if (otherEdge.from === from) { reserved.add(exit); }
                otherSegments.push(...segments(points));
            }
            const origin = cells.get(from);
            const destination = cells.get(to);
            const detour = origin && destination && origin.row === destination.row
                && destination.column !== origin.column + 1;
            const solution = route(boxes.get(from), boxes.get(to), obstacles, reserved, otherSegments, detour);
            if (solution) { routes.set(edge, solution); }
        }
        function scoreDiagram(routes) {
            const routedSegments = [];
            const score = [edges.size - routes.size, 0, 0, 0, 0];
            for (const {points, bends, length} of routes.values()) {
                const [overlap, crossings] = conflicts(points, routedSegments);
                score[1] += overlap;
                score[2] += crossings;
                score[3] += bends;
                score[4] += length;
                routedSegments.push(...segments(points));
            }
            return score;
        }
        const forward = [...edges.values()];
        const backward = [...forward].reverse();
        const orders = [forward, backward, [...forward].sort((a, b) => a.to - b.to)];
        function applyPositions(positions) {
            for (const [element, [x, y]] of positions) {
                element.style.left = x + 'px';
                element.style.top = y + 'px';
            }
        }
        const layouts = customCells
            ? [arrange(chart, originalBoxes, edges, branches, 1, customCells, firstRow)]
            : autoArrange
            ? [arrange(chart, originalBoxes, edges, branches, 1, undefined, 0),
                arrange(chart, originalBoxes, edges, branches, -1, undefined, 0)]
            : [{cells: new Map(), positions: new Map()}];
        const savedPositions = new Map([...layouts[0].positions.keys()].map(element =>
            [element, [parseFloat(element.style.left), parseFloat(element.style.top)]]));
        let routes = new Map();
        let bestLayout = layouts[0];
        let bestScore = [Infinity, Infinity, Infinity, Infinity, Infinity];
        for (const layout of layouts) {
            applyPositions(layout.positions);
            const boxes = measure(chart);
            const obstacles = [...boxes.values()];
            for (const order of orders) {
                const candidate = new Map();
                for (const edge of order) { chooseRoute(candidate, edge, boxes, obstacles, layout.cells); }
                for (const edge of [...order].reverse()) { chooseRoute(candidate, edge, boxes, obstacles, layout.cells); }
                const score = scoreDiagram(candidate);
                if (isBetter(score, bestScore)) {
                    routes = candidate;
                    bestLayout = layout;
                    bestScore = score;
                }
            }
        }
        if (layouts[0].positions.size && bestScore[0] > 0) {
            applyPositions(savedPositions);
            draw(chart, nodes);
            return;
        }
        applyPositions(bestLayout.positions);
        svg.dataset.routingConflicts = bestScore.slice(0, 3).some(value => value > 0) ? 'true' : 'false';
        let width = chart.scrollWidth;
        let height = chart.scrollHeight;
        svg.setAttribute('width', width);
        svg.setAttribute('height', height);
        chart.prepend(svg);
        for (const edge of forward) {
            if (!routes.has(edge)) { continue; }
            const {from, to, segments} = edge;
            const {points, exit} = routes.get(edge);
            const targets = branches.get(from);
            const labels = targets ? targets.flatMap((target, index) => target === to ? [index ? 'No' : 'Yes'] : []) : [];
            const group = svgElement('g', {id: 'linkarr_' + from + '_' + to + '_1'});
            group.append(svgElement('polyline', {points: points.map(point => point.join(',')).join(' ')}));
            const [x, y] = points.at(-1);
            const [dx, dy] = points.at(-2).map((value, axis) => Math.sign(value - points.at(-1)[axis]));
            group.append(svgElement('polygon', {points: [
                [x, y], [x + 8 * dx - 4 * dy, y + 8 * dy + 4 * dx],
                [x + 8 * dx + 4 * dy, y + 8 * dy - 4 * dx]
            ].map(point => point.join(',')).join(' ')}));
            svg.append(group);
            if (labels.length) {
                const [sx, sy] = points[0];
                const [ux, uy] = sides[exit];
                const label = svgElement('text', {
                    x: sx + 8 * ux + (uy ? 4 : 0), y: sy + 10 * uy - (ux ? 5 : 0),
                    'text-anchor': ux < 0 ? 'end' : 'start'
                });
                label.textContent = labels.join(' / ');
                group.append(label);
                if (labels.length > 1 && ux) {
                    // Center shared outcomes along the straight run out of the decision.
                    const turn = points.findIndex(([, py]) => py !== sy);
                    const [lastX] = points[turn < 0 ? points.length - 1 : turn - 1];
                    const midX = (sx + lastX) / 2;
                    label.setAttribute('x', midX);
                    label.setAttribute('text-anchor', 'middle');
                    if (label.getComputedTextLength() + 4 > Math.abs(lastX - sx)) {
                        const yes = svgElement('tspan', {x: midX, dy: -12});
                        const no = svgElement('tspan', {x: midX, dy: 12});
                        yes.textContent = 'Yes /';
                        no.textContent = ' No';
                        label.replaceChildren(yes, no);
                    }
                }
            }
            segments.forEach(element => { element.hidden = true; element.removeAttribute('id'); });
            for (const [px, py] of points) {
                width = Math.max(width, px + 16);
                height = Math.max(height, py + 16);
            }
        }
        svg.setAttribute('width', width);
        svg.setAttribute('height', height);
        return bestLayout;
    }

    return {draw};
})();
