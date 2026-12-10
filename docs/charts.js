// Keeps chart text at its drawn pixel size while a chart's SVG scales with the page, and gives every chart an
// export toolbar: SVG download, PNG download and PNG copy, each in the light or dark theme.
// Strokes keep their size through `vector-effect: non-scaling-stroke` in docs.css; text has no CSS equivalent.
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

    // Export. The page styles charts through docs.css (currentColor, theme variables, dashes), which a file
    // outside the page does not have, so every element gets its computed style inlined.
    const shapeStyles = ['fill', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-dasharray', 'stroke-opacity', 'opacity'];
    const textStyles = [...shapeStyles, 'font-family', 'font-weight', 'text-anchor', 'dominant-baseline'];
    const darkPreferred = matchMedia('(prefers-color-scheme: dark)').matches;

    // Reads the chart under the given theme. Switching and restoring happen in one task, so the page never repaints.
    const snapshot = (svg, theme) => {
        const root = document.documentElement;
        const previous = root.dataset.theme;
        root.dataset.theme = theme;
        try {
            const clone = svg.cloneNode(true);
            const originals = [svg, ...svg.querySelectorAll('*')];
            const copies = [clone, ...clone.querySelectorAll('*')];
            const copyOf = new Map(originals.map((element, index) => [element, copies[index]]));

            originals.forEach((element, index) => {
                const computed = getComputedStyle(element);
                const names = element instanceof SVGTextElement ? textStyles : shapeStyles;
                for (const name of names) {
                    copies[index].style.setProperty(name, computed.getPropertyValue(name));
                }
            });
            for (const [text, size] of sizes.get(svg)) {
                copyOf.get(text).style.fontSize = `${size}px`;
            }

            const box = svg.viewBox.baseVal;
            clone.setAttribute('width', box.width);
            clone.setAttribute('height', box.height);
            clone.style.color = getComputedStyle(svg).color;

            const background = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
            background.setAttribute('x', box.x);
            background.setAttribute('y', box.y);
            background.setAttribute('width', box.width);
            background.setAttribute('height', box.height);
            background.setAttribute('fill', getComputedStyle(document.body).backgroundColor);
            clone.prepend(background);

            return {
                xml: new XMLSerializer().serializeToString(clone),
                width: box.width,
                height: box.height,
            };
        } finally {
            if (undefined === previous) {
                delete root.dataset.theme;
            } else {
                root.dataset.theme = previous;
            }
        }
    };

    // A data URL, not a blob URL: from file:// a blob URL has an opaque origin and may taint the canvas.
    const png = async ({xml, width, height}) => {
        const image = new Image();
        image.src = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(xml)}`;
        await image.decode();

        const canvas = document.createElement('canvas');
        canvas.width = width * 2;
        canvas.height = height * 2;
        canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);

        return new Promise((resolve, reject) => {
            canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('canvas.toBlob gave nothing'))), 'image/png');
        });
    };

    const download = (blob, name) => {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = name;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    };

    const flash = (element, text) => {
        const label = element.textContent;
        element.textContent = text;
        setTimeout(() => {
            element.textContent = label;
        }, 2000);
    };

    const button = (label, action) => {
        const element = document.createElement('button');
        element.type = 'button';
        element.textContent = label;
        element.addEventListener('click', async () => {
            try {
                await action();
            } catch (error) {
                console.error(error);
                flash(element, `${label} failed`);
            }
        });

        return element;
    };

    const counts = new Map();
    for (const svg of charts) {
        const section = svg.closest('section[id]')?.id ?? 'chart';
        const count = (counts.get(section) ?? 0) + 1;
        counts.set(section, count);
        const base = 1 === count ? section : `${section}-${count}`;

        const theme = document.createElement('select');
        theme.setAttribute('aria-label', 'Export theme');
        for (const value of ['light', 'dark']) {
            const selected = ('dark' === value) === darkPreferred;
            theme.add(new Option(value, value, selected, selected));
        }
        const name = (extension) => `${base}-${theme.value}.${extension}`;

        const toolbar = document.createElement('div');
        toolbar.className = 'export';
        toolbar.append(
            theme,
            button('SVG', () => download(new Blob([snapshot(svg, theme.value).xml], {type: 'image/svg+xml'}), name('svg'))),
            button('PNG', async () => download(await png(snapshot(svg, theme.value)), name('png'))),
            button('Copy', async () => {
                if (!window.ClipboardItem || !navigator.clipboard?.write) {
                    throw new Error('Clipboard image copy is not available here');
                }
                await navigator.clipboard.write([new ClipboardItem({'image/png': png(snapshot(svg, theme.value))})]);
            }),
        );
        svg.after(toolbar);
    }
})();
