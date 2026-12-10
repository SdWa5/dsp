// Keeps chart text at its drawn pixel size while a chart's SVG scales with the page.
// Strokes do the same through `vector-effect: non-scaling-stroke` in docs.css; text has no CSS equivalent.
(() => {
    const charts = document.querySelectorAll('figure svg[viewBox]');
    const sizes = new Map();

    for (const svg of charts) {
        const texts = [...svg.querySelectorAll('text')].map((text) => [
            text,
            parseFloat(text.getAttribute('font-size') || getComputedStyle(text).fontSize),
        ]);
        sizes.set(svg, texts);
    }

    const fit = (svg) => {
        const rendered = svg.getBoundingClientRect().width;
        if (0 === rendered) {
            return;
        }
        const scale = svg.viewBox.baseVal.width / rendered;
        for (const [text, size] of sizes.get(svg)) {
            text.style.fontSize = `${size * scale}px`;
        }
    };

    const observer = new ResizeObserver((entries) => {
        for (const entry of entries) {
            fit(entry.target);
        }
    });

    for (const svg of charts) {
        observer.observe(svg);
    }
})();
