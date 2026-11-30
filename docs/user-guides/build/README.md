# User guide build

Rebuilds the sidebar User Guide PDFs (and the Teacher and Student Word copies)
from `docs/user-guides/*.md`. Publishing them is a separate S3 upload; see the
runbook, §11.1.

```bash
pip install pymupdf python-docx        # once; also needs Microsoft Edge
python docs/user-guides/build/build.py --check teacher   # diff only, writes nothing
python docs/user-guides/build/build.py teacher event-manager
python docs/user-guides/build/build.py --all
```

Guides: `event-manager`, `teacher`, `student`, `adjudicator`.

- `templates/<guide>-guide.html` is the last build. It carries the styling;
  only its `<article>` and table of contents are regenerated. A build writes
  the new page back here, so commit it with the PDF.
- The diff printed for each guide is against that last build. Only the
  paragraphs you edited should appear.
- Page previews (4 pages per image) go to `previews/`, which isn't committed.
  Look at every page before uploading.
- The Word copies are styled from `student-guide.docx`.
- Markdown it understands: `##`/`###` headings (numbered or not), paragraphs,
  `- ` lists (a `- **Term** — text` item is drawn as a definition), `  - `
  nested items, `1. ` lists, tables, `![alt](file.png)` images, and
  `**Page: X** (\`route\`)` page chips. Anything else needs a change to
  `convert()`.
