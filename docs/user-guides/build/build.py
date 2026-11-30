"""Rebuild the user guide PDFs (and Word copies) from docs/user-guides/*.md.

    python docs/user-guides/build/build.py teacher event-manager
    python docs/user-guides/build/build.py --all

For each guide it:
  1. converts the Markdown into templates/<guide>.html (the last build, which
     carries the styling): only <article> and the table of contents change;
  2. prints the diff of the article against the last build, so you can check
     only the paragraphs you edited changed;
  3. prints the PDF with headless Edge into docs/user-guides/<guide>.pdf and
     saves page previews (4 pages per PNG) to build/previews/ (git-ignored);
  4. for the teacher and student guides, rebuilds the .docx.

It doesn't upload anything. Publishing is the S3 upload in the runbook, §11.1.

Needs: Microsoft Edge, and `pip install pymupdf python-docx`.
"""

from __future__ import annotations

import argparse
import base64
import copy
import difflib
import html
import os
import re
import subprocess
import sys

import fitz  # pymupdf

HERE = os.path.dirname(os.path.abspath(__file__))
GUIDES_DIR = os.path.dirname(HERE)
TEMPLATES = os.path.join(HERE, 'templates')
PREVIEWS = os.path.join(HERE, 'previews')
EDGE = r'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe'
GUIDES = ('event-manager', 'teacher', 'student', 'adjudicator')
DOCX_GUIDES = {'teacher': 'Teacher Guide', 'student': 'Student Guide'}
# Guides whose bare "**Page: X** (how to get there)" lines are drawn as page chips.
CHIP_GUIDES = {'teacher', 'adjudicator'}


def inline(s: str) -> str:
    s = html.escape(s, quote=False)
    s = re.sub(r'`(.+?)`', r'<code>\1</code>', s)
    s = re.sub(r'\*\*(.+?)\*\*', r'<strong>\1</strong>', s)
    return re.sub(r'\*(.+?)\*', r'<em>\1</em>', s)


def list_html(lines: list[str]) -> str:
    items: list[str] = []
    for line in lines:
        if line.startswith('  - '):
            li = f'<li>{inline(line[4:])}</li>'
            if items and items[-1].startswith('<li><ul'):
                items[-1] = items[-1].replace('</ul></li>', li + '</ul></li>')
            else:
                items.append(f'<li><ul class="nested">{li}</ul></li>')
            continue
        assert line.startswith('- '), line
        d = re.match(r'- \*\*((?:(?!\*\*).)+)\*\* — (.*)', line)
        items.append(f'<li class="def"><dfn>{inline(d[1])}</dfn><span class="def-body">{inline(d[2])}</span></li>' if d else f'<li>{inline(line[2:])}</li>')
    return ''.join(items)


def convert(md: str, chips: bool) -> tuple[list[str], list[str]]:
    """Markdown (without its # title) -> article blocks and TOC entries."""
    out: list[str] = []
    toc: list[str] = []
    for block in re.split(r'\n\s*\n', md.strip()):
        if block.strip() == '---':  # a closing rule; the template has its own footer
            continue
        lines = block.split('\n')
        h2 = re.match(r'## (?:(\d+)\. )?(.*)$', block)
        h3 = re.match(r'### (?:(\d+)\. )?(.*)$', block)
        route_chip = re.match(r'\*\*(Page: .+?)\*\* \(`(.+?)`(.*)\)$', block)
        chip = chips and re.match(r'\*\*(Pages?: .+?)\*\*(.*)$', block)
        image = re.match(r'!\[(.*?)\]\((.+?)\)$', block)
        if h2:
            if toc:
                out.append('</section>')
            num, title = h2.groups()
            sid = f's{len(toc) + 1}'
            num_span = f'<span class="num">{num}</span>' if num else ''
            toc_num = f'<span class="toc-num">{num}</span>' if num else ''
            toc.append(f'<li class="toc-h2"><a href="#{sid}">{toc_num}{inline(title)}</a></li>')
            out.append(f'<section class="chapter" id="{sid}">\n<h2>{num_span}<span class="title">{inline(title)}</span></h2>')
        elif h3:
            num, title = h3.groups()
            num_span = f'<span class="num small">{num}</span>' if num else ''
            out.append(f'<h3>{num_span}<span class="title">{inline(title)}</span></h3>')
        elif route_chip:
            out.append(f'<p class="page-chip"><span class="chip-label">{inline(route_chip[1])}</span><code class="chip-route">{html.escape(route_chip[2] + route_chip[3])}</code></p>')
        elif chip:
            out.append(f'<p class="page-chip"><span class="chip-label">{inline(chip[1])}</span>{inline(chip[2])}</p>')
        elif image:
            alt = html.escape(image[1])
            with open(os.path.join(GUIDES_DIR, image[2]), 'rb') as f:
                data = base64.b64encode(f.read()).decode()
            out.append(f'<div class="mockup" tabindex="0" role="group" aria-label="{alt}"><img alt="{alt}" src="data:image/png;base64,{data}"></div>')
        elif block.startswith('|'):
            def row(line: str, tag: str) -> str:
                return '<tr>' + ''.join(f'<{tag}>{inline(c.strip())}</{tag}>' for c in line.strip('|').split('|')) + '</tr>'
            out.append(f'<div class="table-wrap"><table><thead>{row(lines[0], "th")}</thead><tbody>' + ''.join(row(l, 'td') for l in lines[2:]) + '</tbody></table></div>')
        elif block.startswith('- '):
            items = list_html(lines)
            if out and out[-1].startswith('<ul class="glossary">'):
                out[-1] = out[-1][:-5] + items + '</ul>'
            else:
                out.append('<ul class="glossary">' + items + '</ul>')
        elif re.match(r'\d+\. ', block):
            out.append('<ol>' + ''.join('<li>' + inline(re.sub(r'^\d+\. ', '', l)) + '</li>' for l in lines) + '</ol>')
        else:
            out.append(f'<p>{inline(" ".join(lines))}</p>')
    out.append('</section>')
    return out, toc


def blocks(fragment: str) -> list[str]:
    """One block per line, whitespace between tags ignored, for diffing."""
    fragment = re.sub(r'>\s+<', '><', fragment)
    fragment = re.sub(r'(</(?:p|section|h2|h3|ul|ol|div)>)', r'\1\n', fragment)
    return [l for l in fragment.split('\n') if l.strip()]


def build_html(guide: str) -> tuple[str, list[str]]:
    with open(os.path.join(GUIDES_DIR, f'{guide}-guide.md'), encoding='utf8') as f:
        md = f.read()
    md = re.sub(r'\A# .*\n', '', md)  # the title is in the template's header
    with open(os.path.join(TEMPLATES, f'{guide}-guide.html'), encoding='utf8') as f:
        page = f.read()
    article, toc = convert(md, guide in CHIP_GUIDES)
    old = re.search(r'<article>(.*)</article>', page, re.S)
    assert old, f'{guide}: template has no <article>'
    new = '\n' + '\n'.join(article) + '\n'
    diff = list(difflib.unified_diff(blocks(old[1]), blocks(new), lineterm='', n=0))
    page = page[:old.start(1)] + new + page[old.end(1):]
    page = re.sub(r'(<nav class="toc".*?<ul>).*?(</ul>)', lambda m: m[1] + '\n' + '\n'.join(toc) + '\n' + m[2], page, count=1, flags=re.S)
    return page, diff


def print_pdf(guide: str, page_html: str) -> str:
    html_path = os.path.join(TEMPLATES, f'{guide}-guide.html')
    pdf_path = os.path.join(GUIDES_DIR, f'{guide}-guide.pdf')
    with open(html_path, 'w', encoding='utf8') as f:
        f.write(page_html)
    if os.path.exists(pdf_path):
        os.remove(pdf_path)
    subprocess.run([
        EDGE, '--headless', '--disable-gpu', '--user-data-dir=' + os.path.join(PREVIEWS, 'edge'),
        '--no-pdf-header-footer', '--virtual-time-budget=10000', f'--print-to-pdf={pdf_path}',
        'file:///' + html_path.replace(os.sep, '/'),
    ], timeout=180, capture_output=True)
    assert os.path.exists(pdf_path), f'{guide}: Edge did not write the PDF'
    return pdf_path


def previews(guide: str, pdf_path: str) -> None:
    doc = fitz.open(pdf_path)
    print(f'{guide}: {len(doc)} pages, title "{doc.metadata["title"]}", characters per page {[len(p.get_text()) for p in doc]}')
    for k in range((len(doc) + 3) // 4):
        sheet = fitz.open()
        sheet.new_page(width=2448, height=792)
        for i in range(4):
            if k * 4 + i < len(doc):
                sheet[0].show_pdf_page(fitz.Rect(i * 612, 0, i * 612 + 612, 792), doc, k * 4 + i)
        out = os.path.join(PREVIEWS, f'{guide}-{k}.png')
        sheet[0].get_pixmap(dpi=60).save(out)
        print('  preview', out)


def build_docx(guide: str, title: str) -> None:
    """Word copy, styled from student-guide.docx (the house formatting)."""
    import docx
    from docx.oxml.ns import qn
    from docx.shared import Pt

    with open(os.path.join(GUIDES_DIR, f'{guide}-guide.md'), encoding='utf8') as f:
        md = f.read().strip()
    w = docx.Document(os.path.join(GUIDES_DIR, 'student-guide.docx'))
    first: dict = {}
    for p in w.paragraphs:
        first.setdefault(p.style.name, copy.deepcopy(p._p.pPr) if p._p.pPr is not None else None)
    for p in list(w.paragraphs):
        p._p.getparent().remove(p._p)

    def runs(p, text: str, size: int) -> None:
        for tok in re.split(r'(\*\*.+?\*\*|\*[^*]+\*|`[^`]+`)', text):
            if not tok:
                continue
            b = tok.startswith('**')
            i = not b and tok.startswith('*')
            c = tok.startswith('`')
            r = p.add_run(tok[2:-2] if b else tok[1:-1] if i or c else tok)
            r.bold = b
            r.italic = True if i else None
            r.font.name = 'Calibri'
            r.font.size = Pt(size)

    def add(style: str, text: str, size: int):
        p = w.add_paragraph(style=style)
        if first.get(style) is not None:
            if p._p.pPr is not None:
                p._p.remove(p._p.pPr)
            p._p.insert(0, copy.deepcopy(first[style]))
        runs(p, text, size)
        return p

    numbering = w.part.numbering_part._element
    num_id = w.styles['List Number'].element.pPr.numPr.numId.val
    abstract_id = next(n for n in numbering.findall(qn('w:num')) if n.get(qn('w:numId')) == str(num_id)).find(qn('w:abstractNumId')).get(qn('w:val'))

    def restart_numbering():
        num = numbering.add_num(int(abstract_id))
        num.add_lvlOverride(0).add_startOverride(1)
        return num.numId

    for block in re.split(r'\n\s*\n', md):
        lines = block.split('\n')
        if block.startswith('# '):
            add('Title', block[2:], 24).runs[0].bold = True
        elif block.startswith('## '):
            add('Heading 1', block[3:], 18)
        elif block.startswith('### '):
            add('Heading 2', block[4:], 15)
        elif block.startswith('- '):
            for k, line in enumerate(lines):
                nested = line.startswith('  - ')
                assert nested or line.startswith('- '), line
                p = add('List Bullet 2' if nested else 'List Bullet', line[4:] if nested else line[2:], 11)
                if k + 1 < len(lines) and not nested and lines[k + 1].startswith('  - '):
                    p.paragraph_format.keep_with_next = True
        elif re.match(r'\d+\. ', block):
            n = restart_numbering()
            for line in lines:
                p = add('List Number', re.sub(r'^\d+\. ', '', line), 11)
                pr = p._p.get_or_add_pPr().get_or_add_numPr()
                pr.get_or_add_ilvl().val = 0
                pr.get_or_add_numId().val = n
        else:
            if block.strip() == '---':
                continue
            p = add('Normal', ' '.join(lines), 11)
            if block.rstrip().endswith(':') or re.match(r'\*\*Pages?: ', block):
                p.paragraph_format.keep_with_next = True
    w.core_properties.title = title
    out = os.path.join(GUIDES_DIR, f'{guide}-guide.docx')
    w.save(out)

    check = docx.Document(out)
    norm = lambda s: re.sub(r'[^a-z0-9]+', '', s.lower())
    same = norm(re.sub(r'(?m)^\d+\. ', '', md)) == norm(''.join(p.text for p in check.paragraphs))
    stray = [p.text[:50] for p in check.paragraphs if '*' in p.text or '`' in p.text]
    print(f'{guide}: docx text matches the Markdown: {same}; leftover markup: {stray or "none"}')


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    parser.add_argument('guides', nargs='*', help=f'guides to rebuild: {", ".join(GUIDES)}')
    parser.add_argument('--all', action='store_true', help='rebuild every guide')
    parser.add_argument('--check', action='store_true', help='only show the diff; write nothing')
    args = parser.parse_args()
    guides = GUIDES if args.all else args.guides
    if not guides:
        parser.error('name at least one guide, or use --all')
    unknown = [g for g in guides if g not in GUIDES]
    if unknown:
        parser.error(f'unknown guide(s): {", ".join(unknown)}; choose from {", ".join(GUIDES)}')
    os.makedirs(PREVIEWS, exist_ok=True)
    for guide in guides:
        page_html, diff = build_html(guide)
        print(f'==== {guide}: {len(diff)} diff lines against the last build')
        for line in diff:
            print('   ', line[:240])
        if args.check:
            continue
        previews(guide, print_pdf(guide, page_html))
        if guide in DOCX_GUIDES:
            build_docx(guide, DOCX_GUIDES[guide])
    return 0


if __name__ == '__main__':
    sys.exit(main())
