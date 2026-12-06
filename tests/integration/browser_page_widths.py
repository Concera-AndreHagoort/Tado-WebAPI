"""Verify the shared page width using the actual application markup and CSS."""
from pathlib import Path
import os
from playwright.sync_api import sync_playwright
from browser_fixture import application_html

root = Path(__file__).resolve().parents[2] / 'public'
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('CLIMATE_CHROMIUM_BIN', '/usr/bin/chromium'), headless=True, args=['--no-sandbox'])
    for theme, width in [('dark', 1920), ('light', 1920), ('dark', 1280), ('dark', 390), ('light', 390)]:
        page = browser.new_page(viewport={'width': width, 'height': 1000})
        page.set_content(application_html(root))
        page.add_style_tag(content=(root / 'style.css').read_text())
        bounds = page.evaluate('''theme => {
            document.documentElement.dataset.theme = theme;
            const pages = ['providers', 'api', 'notifications', 'audit'];
            const edges = e => {const r = e.getBoundingClientRect();return [r.left, r.right];};
            const result = {};
            for (const id of pages) {
                for (const other of pages) document.getElementById(other).hidden = other !== id;
                const panel = document.getElementById(id);
                result[id] = edges(panel);
                const children = {providers:'#provider-cards',api:'.api-request',notifications:'.notification-filters',audit:'.audit-filters'};
                result[id + '_content'] = edges(panel.querySelector(children[id]));
                if (document.documentElement.scrollWidth > innerWidth + 1) throw Error('Horizontal page overflow: ' + id);
            }
            return result;
        }''', theme)
        reference = bounds['audit']
        assert reference[1] > reference[0], bounds
        for name, edges in bounds.items():
            assert all(abs(a-b) <= 1 for a,b in zip(edges, reference)), (theme, width, name, edges, reference)
        print(f'{theme} {width}: all four pages and content edges match ({reference[1]-reference[0]:.1f}px)', flush=True)
        page.close()
    browser.close()
