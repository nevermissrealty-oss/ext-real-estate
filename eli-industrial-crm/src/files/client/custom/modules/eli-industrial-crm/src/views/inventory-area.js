define('eli-industrial-crm:views/inventory-area', [], () => {
    const labels = {circle: 'Circle', rectangle: 'Rectangle', polygon: 'Polygon'};
    const maxVertices = 40;
    const epsilon = 1e-10;
    const validPoint = point => Array.isArray(point) && point.length === 2 &&
        point.every(Number.isFinite) && Math.abs(point[0]) <= 90 && Math.abs(point[1]) <= 180;

    function distance(a, b) {
        const radians = degrees => degrees * Math.PI / 180;
        const lat = radians(b[0] - a[0]);
        const lon = radians(b[1] - a[1]);
        const chord = Math.sin(lat / 2) ** 2 +
            Math.cos(radians(a[0])) * Math.cos(radians(b[0])) * Math.sin(lon / 2) ** 2;
        return 2 * 6371000 * Math.asin(Math.sqrt(Math.min(1, chord)));
    }

    function create(kind, points) {
        if (!Object.hasOwn(labels, kind) || !Array.isArray(points) || !points.every(validPoint)) return null;
        if (kind === 'polygon') {
            if (points.length < 3 || points.length > maxVertices ||
                new Set(points.map(point => point.join(','))).size !== points.length) return null;
            const [lat, lon] = points[0];
            // Translate before the shoelace calculation so a small block does not lose precision.
            const area = points.reduce((total, [a, b], i) => {
                const [c, d] = points[(i + 1) % points.length];
                return total + (a - lat) * (d - lon) - (c - lat) * (b - lon);
            }, 0);
            if (Math.abs(area) < epsilon) return null;
        } else {
            if (points.length !== 2 || distance(...points) < 1) return null;
            if (kind === 'rectangle' && (
                Math.abs(points[0][0] - points[1][0]) < epsilon || Math.abs(points[0][1] - points[1][1]) < epsilon
            )) return null;
        }
        return {kind, points: points.map(point => [...point]), ...(kind === 'circle' ? {radius: distance(...points)} : {})};
    }

    function polygonContains(vertices, [lat, lon]) {
        let inside = false;
        for (let i = 0, j = vertices.length - 1; i < vertices.length; j = i++) {
            const [a, b] = vertices[j];
            const [c, d] = vertices[i];
            const cross = (lat - a) * (d - b) - (lon - b) * (c - a);
            const length = Math.hypot(c - a, d - b);
            if (length && Math.abs(cross) <= epsilon * length &&
                lat >= Math.min(a, c) - epsilon && lat <= Math.max(a, c) + epsilon &&
                lon >= Math.min(b, d) - epsilon && lon <= Math.max(b, d) + epsilon) return true;
            if ((a > lat) !== (c > lat) && lon < b + (d - b) * (lat - a) / (c - a)) inside = !inside;
        }
        return inside;
    }

    function contains(area, point) {
        if (!validPoint(point)) return false;
        if (area.kind === 'circle') return distance(area.points[0], point) <= area.radius + 0.001;
        if (area.kind === 'rectangle') {
            return point.every((value, i) => value >= Math.min(...area.points.map(p => p[i])) &&
                value <= Math.max(...area.points.map(p => p[i])));
        }
        return polygonContains(area.points, point);
    }

    return {labels, maxVertices, create, contains};
});
