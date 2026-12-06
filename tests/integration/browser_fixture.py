"""Load app markup for DOM fixtures without version-specific external asset tags."""
import re


def application_html(public_root):
    html = (public_root / 'app.html').read_text()
    html = re.sub(r'<link\b[^>]*href=["\'](?:\./|/)?style\.css(?:\?[^"\']*)?["\'][^>]*>', '', html, flags=re.I)
    html = re.sub(r'<script\b[^>]*src=["\'](?:\./|/)?(?:app|pwa)\.js(?:\?[^"\']*)?["\'][^>]*>\s*</script>', '', html, flags=re.I)
    return html
