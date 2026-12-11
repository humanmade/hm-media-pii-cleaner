"""
Generate the PDF corpus fixtures in tests/corpus/fixtures/generated/.

Every fixture carries fake personal metadata built from fixed marker strings
(PIIMARK-...-Q7X), so a leak in a sanitized file can be found byte-wise, plus
an allowed title that must survive.

Run from the repository root:

    uv run --with pikepdf==10.18.3 --with pyhanko==0.38.2 --with pyhanko-certvalidator==0.33.0 python -I tests/corpus/generate/generate.py

Needs the `qpdf` command line tool. Output is equivalent from run to run, not
byte-identical: the signed and encrypted fixtures contain fresh random values.
The script also writes test-only files in fixtures/harness/ for the harness self-tests (not in the
manifest: a leak in a superseded revision, extra personal XMP fields, files with a known number
of revisions and files with bytes left outside the current document), and updates
tests/corpus/manifest.json (file, features, markers, text), keeping each entry's recorded `expect`
and any entry it doesn't generate.
"""

import datetime
import io
import json
import re
import shutil
import subprocess
import sys
import tempfile
import zlib
from pathlib import Path

import pikepdf
from pikepdf import Array, Dictionary, Name, Pdf, String

CORPUS = Path(__file__).resolve().parents[1]
FIXTURES = CORPUS / 'fixtures'
OUT = FIXTURES / 'generated'
HARNESS = FIXTURES / 'harness'
MANIFEST = CORPUS / 'manifest.json'

TITLE = 'Test bed title'
USER_PASSWORD = 'user-pass-Q7X'
OWNER_PASSWORD = 'owner-pass-Q7X'

MARKERS = {
    'author': 'PIIMARK-AUTHOR-Q7X',
    'creator': 'PIIMARK-CREATOR-Q7X',
    'producer': 'PIIMARK-PRODUCER-Q7X',
    'subject': 'PIIMARK-SUBJECT-Q7X',
    'keywords': 'PIIMARK-KEYWORDS-Q7X',
    'msip': 'PIIMARK-MSIP-Q7X',
    'xmp_creator': 'PIIMARK-XMPCREATOR-Q7X',
    'xmp_tool': 'PIIMARK-XMPTOOL-Q7X',
    'xmp_producer': 'PIIMARK-XMPPRODUCER-Q7X',
    'xmp_document_id': 'PIIMARK-XMPDOCID-Q7X',
}
OFFICE_MARKERS = {
    'author_email': 'PIIMARK-AUTHOREMAIL-Q7X',
    'author_email_name': 'PIIMARK-AUTHOREMAILNAME-Q7X',
    'company': 'PIIMARK-COMPANY-Q7X',
    'last_modified_by': 'PIIMARK-LASTMODBY-Q7X',
    'xmp_owner': 'PIIMARK-XMPOWNER-Q7X',
    'caption_writer': 'PIIMARK-CAPTIONWRITER-Q7X',
}
ANNOTATION_MARKERS = {
    'annotation_text': 'PIIMARK-ANNOTTEXT-Q7X',
    'annotation_highlight': 'PIIMARK-ANNOTHIGHLIGHT-Q7X',
    'annotation_popup': 'PIIMARK-ANNOTPOPUP-Q7X',
}
IMAGE_MARKERS = {
    'image_creator': 'PIIMARK-IMGXMPCREATOR-Q7X',
    'image_tool': 'PIIMARK-IMGXMPTOOL-Q7X',
}
MSIP_KEY = 'MSIP_Label_00000000-0000-0000-0000-000000000000_SiteId'
CREATION_DATE = "D:20240102030405+00'00'"


def xmp_packet(creator, tool, producer, document_id, extra=''):
    """Build an XMP packet with personal properties and the allowed title."""
    padding = (' ' * 99 + '\n') * 6
    return (
        '<?xpacket begin="﻿" id="W5M0MpCehiHzreSzNTczkc9d"?>\n'
        '<x:xmpmeta xmlns:x="adobe:ns:meta/">\n'
        '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">\n'
        '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"'
        ' xmlns:xmp="http://ns.adobe.com/xap/1.0/"'
        ' xmlns:pdf="http://ns.adobe.com/pdf/1.3/"'
        ' xmlns:xmpMM="http://ns.adobe.com/xap/1.0/mm/">\n'
        f'<dc:title><rdf:Alt><rdf:li xml:lang="x-default">{TITLE}</rdf:li></rdf:Alt></dc:title>\n'
        f'<dc:creator><rdf:Seq><rdf:li>{creator}</rdf:li></rdf:Seq></dc:creator>\n'
        f'<xmp:CreatorTool>{tool}</xmp:CreatorTool>\n'
        f'<pdf:Producer>{producer}</pdf:Producer>\n'
        f'<xmpMM:DocumentID>uuid:{document_id}</xmpMM:DocumentID>\n'
        f'{extra}'
        '</rdf:Description>\n'
        '</rdf:RDF>\n'
        '</x:xmpmeta>\n'
        f'{padding}<?xpacket end="w"?>'
    ).encode('utf-8')


def document_xmp():
    return xmp_packet(MARKERS['xmp_creator'], MARKERS['xmp_tool'], MARKERS['xmp_producer'], MARKERS['xmp_document_id'])


def info_entries(title=TITLE):
    """The /Info entries as (key, value) pairs: personal values plus the allowed title and date."""
    return [
        ('Title', title),
        ('Author', MARKERS['author']),
        ('Creator', MARKERS['creator']),
        ('Producer', MARKERS['producer']),
        ('Subject', MARKERS['subject']),
        ('Keywords', MARKERS['keywords']),
        ('CreationDate', CREATION_DATE),
        (MSIP_KEY, MARKERS['msip']),
    ]


def flate(data):
    return zlib.compress(data, 9)


def flate_stream(pdf, data, **entries):
    stream = pdf.make_stream(b'')
    stream.write(flate(data), filter=Name.FlateDecode)
    for key, value in entries.items():
        stream[Name('/' + key)] = value
    return stream


def xmp_stream(pdf, packet, compressed=False):
    stream = pdf.make_stream(b'')
    if compressed:
        stream.write(flate(packet), filter=Name.FlateDecode)
    else:
        stream.write(packet)
    stream.Type = Name.Metadata
    stream.Subtype = Name.XML
    return pdf.make_indirect(stream)


def body_text(number):
    return f'Test bed page {number} body text'


def page_text(label):
    return f'BT /F1 18 Tf 72 720 Td ({label}) Tj ET\n'.encode()


def build_base(pages=1, xmp_compressed=False, title=TITLE, content=None, extra_info=(), extra_xmp=''):
    """A small PDF with personal metadata in /Info and the document XMP."""
    pdf = Pdf.new()
    font = pdf.make_indirect(Dictionary(Type=Name.Font, Subtype=Name.Type1, BaseFont=Name.Helvetica))
    for number in range(1, pages + 1):
        page = pdf.add_blank_page(page_size=(612, 792))
        body = content(number) if content else page_text(body_text(number))
        page.Contents = pdf.make_indirect(flate_stream(pdf, body))
        page.Resources = Dictionary(Font=Dictionary(F1=font))
    pdf.docinfo = pdf.make_indirect(Dictionary({f'/{key}': String(value) for key, value in [*info_entries(title), *extra_info]}))
    packet = xmp_packet(MARKERS['xmp_creator'], MARKERS['xmp_tool'], MARKERS['xmp_producer'], MARKERS['xmp_document_id'], extra_xmp)
    pdf.Root.Metadata = xmp_stream(pdf, packet, xmp_compressed)
    return pdf


def save(pdf, path, **options):
    options.setdefault('object_stream_mode', pikepdf.ObjectStreamMode.disable)
    pdf.save(
        path, static_id=True, compress_streams=False, recompress_flate=False,
        stream_decode_level=pikepdf.StreamDecodeLevel.none, **options,
    )


def qpdf(*args, check=True):
    result = subprocess.run(['qpdf', *args], capture_output=True)
    if check and result.returncode != 0:
        raise RuntimeError(f"qpdf {' '.join(args)} failed ({result.returncode}): {result.stderr.decode(errors='replace')}")
    return result


def qpdf_convert(source, target, *options):
    qpdf('--static-id', '--compress-streams=n', '--stream-data=preserve', *options, str(source), str(target))


def classic_bytes(pdf):
    buffer = io.BytesIO()
    save(pdf, buffer)
    return buffer.getvalue()


# --- Variants -----------------------------------------------------------------


def make_classic_xref(path):
    save(build_base(), path)


def deflate_root_metadata(raw):
    """Compress the document XMP stream in a classic-xref file and rebuild the xref table.

    qpdf always writes the root metadata stream uncompressed, so the compressed
    stream has to be put in after saving.
    """
    table = raw.rindex(b'\nxref\n') + 1
    head, tail = raw[:table], raw[table:]
    pattern = re.compile(rb'<< /Subtype /XML /Type /Metadata /Length \d+ >>\nstream\n(.*?)\nendstream', re.DOTALL)
    match = pattern.search(head)
    packed = flate(match.group(1))
    replacement = b'<< /Filter /FlateDecode /Subtype /XML /Type /Metadata /Length %d >>\nstream\n%s\nendstream' % (len(packed), packed)
    head = head[:match.start()] + replacement + head[match.end():]
    offsets = [match.start() for match in re.finditer(rb'(?m)^\d+ 0 obj\n', head)]
    size = int(re.search(rb'/Size (\d+)', tail).group(1))
    if len(offsets) != size - 1:
        raise RuntimeError('Unexpected object count while rebuilding the xref table.')
    entries = b''.join(b'%010d 00000 n \n' % offset for offset in offsets)
    trailer = tail[tail.index(b'trailer'):tail.index(b'startxref')]
    return head + b'xref\n0 %d\n0000000000 65535 f \n' % size + entries + trailer + b'startxref\n%d\n%%%%EOF\n' % len(head)


def make_xmp_compressed(path):
    path.write_bytes(deflate_root_metadata(classic_bytes(build_base())))


def make_object_streams(path, tmp):
    base = tmp / 'object-streams-base.pdf'
    save(build_base(), base)
    qpdf_convert(base, path, '--object-streams=generate')


def make_linearized(path, tmp):
    base = tmp / 'linearized-base.pdf'
    save(build_base(), base)
    qpdf_convert(base, path, '--linearize')


def make_hybrid(path):
    """Classic xref table plus /XRefStm. Only the Info dictionary lives in an object stream.

    The classic table leaves the Info object out, and the xref stream that /XRefStm points to
    finds it. A reader that ignores /XRefStm sees no Info dictionary but a complete page.
    """
    info = '<< ' + ' '.join(
        f'/{key} ({value})' for key, value in info_entries()
    ) + ' >>'
    header = '6 0 '
    object_stream = (header + info).encode()
    content = flate(page_text(body_text(1)))
    xmp = document_xmp()

    buffer = io.BytesIO()
    offsets = {}

    def add(number, dictionary, stream=None):
        offsets[number] = buffer.tell()
        buffer.write(f'{number} 0 obj\n'.encode())
        if stream is None:
            buffer.write(dictionary.encode() + b'\nendobj\n')
        else:
            buffer.write(dictionary.replace('LEN', str(len(stream))).encode() + b'\nstream\n' + stream + b'\nendstream\nendobj\n')

    buffer.write(b'%PDF-1.5\n%\xe2\xe3\xcf\xd3\n')
    add(1, '<< /Type /Catalog /Pages 2 0 R /Metadata 8 0 R >>')
    add(2, '<< /Type /Pages /Kids [3 0 R] /Count 1 >>')
    add(3, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 7 0 R >> >> >>')
    add(4, '<< /Filter /FlateDecode /Length LEN >>', content)
    add(5, f'<< /Type /ObjStm /N 1 /First {len(header)} /Filter /FlateDecode /Length LEN >>', flate(object_stream))
    add(7, '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>')
    add(8, '<< /Type /Metadata /Subtype /XML /Length LEN >>', xmp)
    # Object 6 is in the object stream. It has no table entry and is found through /XRefStm.
    xref_stream = bytes([2, 0, 5, 0])
    add(9, '<< /Type /XRef /Size 10 /W [1 2 1] /Index [6 1] /Length LEN >>', xref_stream)

    table_offset = buffer.tell()
    lines = ['xref', '0 6', '0000000000 65535 f ']
    lines += [f'{offsets[number]:010d} 00000 n ' for number in range(1, 6)]
    lines += ['7 3'] + [f'{offsets[number]:010d} 00000 n ' for number in (7, 8, 9)]
    buffer.write(('\n'.join(lines) + '\n').encode())
    buffer.write(
        f'trailer\n<< /Size 10 /Root 1 0 R /Info 6 0 R /XRefStm {offsets[9]} '
        f'/ID [<00112233445566778899aabbccddeeff><00112233445566778899aabbccddeeff>] >>\n'
        f'startxref\n{table_offset}\n%%EOF\n'.encode()
    )
    path.write_bytes(buffer.getvalue())


def make_incremental(path):
    """Revision 1 carries the marker metadata (Info plus compressed XMP). Revision 2 replaces both with clean objects."""
    raw = deflate_root_metadata(classic_bytes(build_base(title='Superseded title (first revision)')))
    with Pdf.open(io.BytesIO(raw)) as pdf:
        numbers = sorted([(pdf.trailer.Info.objgen[0], 'info'), (pdf.Root.Metadata.objgen[0], 'xmp')])
        root_number = pdf.Root.objgen[0]
        info_number = pdf.trailer.Info.objgen[0]
        size = int(pdf.trailer.Size)
        identifier = ''.join(bytes(part).hex() for part in pdf.trailer.ID[:1])
    previous = int(re.findall(rb'startxref\s+(\d+)', raw)[-1])

    clean_xmp = (
        '<?xpacket begin="\ufeff" id="W5M0MpCehiHzreSzNTczkc9d"?>\n'
        '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
        '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/">'
        f'<dc:title><rdf:Alt><rdf:li xml:lang="x-default">{TITLE}</rdf:li></rdf:Alt></dc:title>'
        '</rdf:Description></rdf:RDF></x:xmpmeta>\n<?xpacket end="w"?>'
    ).encode('utf-8')
    bodies = {
        'info': f'<< /Title ({TITLE}) >>'.encode(),
        'xmp': b'<< /Type /Metadata /Subtype /XML /Length %d >>\nstream\n%s\nendstream' % (len(clean_xmp), clean_xmp),
    }

    update = io.BytesIO()
    update.write(raw)
    if not raw.endswith(b'\n'):
        update.write(b'\n')
    offsets = {}
    for number, kind in numbers:
        offsets[number] = update.tell()
        update.write(f'{number} 0 obj\n'.encode() + bodies[kind] + b'\nendobj\n')
    table = update.tell()
    sections = ''.join(f'{number} 1\n{offsets[number]:010d} 00000 n \n' for number, _ in numbers)
    update.write(
        f'xref\n{sections}'
        f'trailer\n<< /Size {size} /Root {root_number} 0 R /Info {info_number} 0 R /Prev {previous} '
        f'/ID [<{identifier}><{identifier}>] >>\nstartxref\n{table}\n%%EOF\n'.encode()
    )
    path.write_bytes(update.getvalue())


def append_update(raw, bodies):
    """Append a classic-xref incremental update that replaces the given objects (number -> body bytes)."""
    with Pdf.open(io.BytesIO(raw)) as pdf:
        root_number = pdf.Root.objgen[0]
        info_number = pdf.trailer.Info.objgen[0]
        size = int(pdf.trailer.Size)
        identifier = ''.join(bytes(part).hex() for part in pdf.trailer.ID[:1])
    previous = int(re.findall(rb'startxref\s+(\d+)', raw)[-1])

    update = io.BytesIO()
    update.write(raw if raw.endswith(b'\n') else raw + b'\n')
    offsets = {}
    for number in sorted(bodies):
        offsets[number] = update.tell()
        update.write(f'{number} 0 obj\n'.encode() + bodies[number] + b'\nendobj\n')
    table = update.tell()
    sections = ''.join(f'{number} 1\n{offsets[number]:010d} 00000 n \n' for number in sorted(bodies))
    update.write(
        f'xref\n{sections}trailer\n<< /Size {size} /Root {root_number} 0 R /Info {info_number} 0 R /Prev {previous} '
        f'/ID [<{identifier}><{identifier}>] >>\nstartxref\n{table}\n%%EOF\n'.encode()
    )
    return update.getvalue()


def info_number_of(raw):
    with Pdf.open(io.BytesIO(raw)) as pdf:
        return pdf.trailer.Info.objgen[0]


def make_personal_fields(path):
    """Test-only: a file with only the allowed title in /Info and personal fields no marker covers, in XMP."""
    pdf = build_base()
    pdf.docinfo = pdf.make_indirect(Dictionary({'/Title': String(TITLE)}))
    packet = (
        '<?xpacket begin="\ufeff" id="W5M0MpCehiHzreSzNTczkc9d"?>\n'
        '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
        '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/"'
        ' xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/"'
        ' xmlns:Iptc4xmpCore="http://iptc.org/std/Iptc4xmpCore/1.0/xmlns/">'
        f'<dc:title><rdf:Alt><rdf:li xml:lang="x-default">{TITLE}</rdf:li></rdf:Alt></dc:title>'
        '<photoshop:AuthorsPosition>Test position</photoshop:AuthorsPosition>'
        '<Iptc4xmpCore:CreatorContactInfo rdf:parseType="Resource">'
        '<Iptc4xmpCore:CiEmailWork>test@example.com</Iptc4xmpCore:CiEmailWork>'
        '</Iptc4xmpCore:CreatorContactInfo>'
        '</rdf:Description></rdf:RDF></x:xmpmeta>\n<?xpacket end="w"?>'
    ).encode('utf-8')
    pdf.Root.Metadata = xmp_stream(pdf, packet)
    save(pdf, path)


def make_revision_files(directory, tmp):
    """Test-only files with a known number of revisions, for the harness's revision count."""
    base = tmp / 'revisions-base.pdf'
    save(build_base(), base)
    linearized = directory / 'linearized.pdf'
    qpdf_convert(base, linearized, '--linearize')
    update = lambda raw: append_update(raw, {info_number_of(raw): f'<< /Title ({TITLE}) >>'.encode()})
    original = linearized.read_bytes()
    updated = update(original)
    (directory / 'linearized-update.pdf').write_bytes(updated)

    # The same file with /L set to its new length, so qpdf still calls it linearized.
    full_length = updated.replace(f'/L {len(original)} '.encode(), f'/L {len(updated)} '.encode())
    if len(full_length) != len(updated) or full_length == updated:
        raise SystemExit('linearized-update-full-length.pdf: /L could not be replaced in place')
    (directory / 'linearized-update-full-length.pdf').write_bytes(full_length)

    stale = build_base()
    stale.Root.Stale = Dictionary(Linearized=1, L=1, H=[0, 0], O=3, E=0, N=1, T=0)
    (directory / 'stale-linearization-update.pdf').write_bytes(update(classic_bytes(stale)))

    text = build_base()
    text.pages[0].Contents = text.make_indirect(text.make_stream(b'BT /F1 12 Tf 72 720 Td (startxref 123) Tj ET\n'))
    save(text, directory / 'startxref-in-page-text.pdf')


class RawFile:
    """A PDF written byte by byte, so every object sits exactly where a test needs it."""

    def __init__(self, version='1.5'):
        self.buffer = io.BytesIO()
        self.offsets = {}
        self.buffer.write(f'%PDF-{version}\n'.encode() + b'%\xe2\xe3\xcf\xd3\n')

    def add(self, number, dictionary, stream=None):
        """Write an object and record its offset. `LEN` in the dictionary becomes the stream's length."""
        self.offsets[number] = self.buffer.tell()
        self.buffer.write(f'{number} 0 obj\n'.encode())
        if stream is None:
            self.buffer.write(dictionary.encode() + b'\nendobj\n')
        else:
            self.buffer.write(dictionary.replace('LEN', str(len(stream))).encode() + b'\nstream\n' + stream + b'\nendstream\nendobj\n')

    def add_page_tree(self, catalog='<< /Type /Catalog /Pages 2 0 R >>', page_entries='', contents=None):
        """Write objects 1 to 4: the catalog, the page tree, one page and its content stream."""
        self.add(1, catalog)
        self.add(2, '<< /Type /Pages /Kids [3 0 R] /Count 1 >>')
        self.add(3, f'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R{page_entries} /Resources << /Font << /F1 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> >> >> >>')
        self.add(4, *(contents or ('<< /Filter /FlateDecode /Length LEN >>', flate(page_text(body_text(1))))))

    def xref_stream(self, number, entries, size, index, extra):
        """Write a cross-reference stream with /Root 1 0 R and /Info 7 0 R, and its `startxref`."""
        rows = b''.join(bytes([kind]) + field.to_bytes(4, 'big') + bytes([generation]) for kind, field, generation in entries)
        spans = ' '.join(f'{first} {count}' for first, count in index)
        offset = self.offsets[number] = self.buffer.tell()
        self.buffer.write(
            f'{number} 0 obj\n<< /Type /XRef /Size {size} /W [1 4 1] /Index [{spans}] /Root 1 0 R /Info 7 0 R {extra} /Length {len(rows)} >>\n'
            .encode() + b'stream\n' + rows + b'\nendstream\nendobj\n'
        )
        self.buffer.write(f'startxref\n{offset}\n%%EOF\n'.encode())

    def xref_table(self, numbers, size, previous=None):
        """Write a classic table for the given objects, a trailer with /Root 1 0 R and /Info 5 0 R, and its `startxref`.

        Returns the table's offset, for the /Prev of an update.
        """
        offset = self.buffer.tell()
        rows = '0 1\n0000000000 65535 f \n' if previous is None else ''
        rows += ''.join(f'{number} 1\n{self.offsets[number]:010d} 00000 n \n' for number in sorted(numbers))
        prev = '' if previous is None else f' /Prev {previous}'
        self.buffer.write(
            f'xref\n{rows}trailer\n<< /Size {size} /Root 1 0 R /Info 5 0 R{prev} >>\nstartxref\n{offset}\n%%EOF\n'.encode()
        )
        return offset

    def write(self, path):
        path.write_bytes(self.buffer.getvalue())


def creator_xmp():
    """A short XMP packet whose only personal value is the dc:creator marker."""
    return (
        '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
        '<rdf:Description rdf:about="" xmlns:dc="http://purl.org/dc/elements/1.1/">'
        f'<dc:creator><rdf:Seq><rdf:li>{MARKERS["xmp_creator"]}</rdf:li></rdf:Seq></dc:creator>'
        '</rdf:Description></rdf:RDF></x:xmpmeta>'
    ).encode()


def make_superseded_leak(path):
    """Test-only file for the harness: Info and XMP markers sit only in compressed objects of revision 1.

    Revision 2 replaces them with clean objects of the same numbers, so qpdf --qdf and exiftool
    show a clean file while the markers are still in the bytes.
    """
    raw = RawFile()
    header = '7 0 '
    info = f'<< /Title ({TITLE}) /Author ({MARKERS["author"]}) >>'

    raw.add_page_tree('<< /Type /Catalog /Pages 2 0 R /Metadata 5 0 R >>')
    raw.add(5, '<< /Type /Metadata /Subtype /XML /Filter /FlateDecode /Length LEN >>', flate(creator_xmp()))
    raw.add(6, f'<< /Type /ObjStm /N 1 /First {len(header)} /Filter /FlateDecode /Length LEN >>', flate((header + info).encode()))
    first = raw.buffer.tell()
    entries = [(0, 0, 255)] + [(1, raw.offsets[number], 0) for number in range(1, 7)] + [(2, 6, 0), (1, first, 0)]
    raw.xref_stream(8, entries, 9, [(0, 9)], '')

    raw.add(1, '<< /Type /Catalog /Pages 2 0 R >>')
    raw.add(5, '<< /Type /Metadata /Subtype /XML /Length 0 >>', b'')
    raw.add(7, f'<< /Title ({TITLE}) >>')
    second = raw.buffer.tell()
    entries = [(1, raw.offsets[1], 0), (1, raw.offsets[5], 0), (1, raw.offsets[7], 0), (1, second, 0)]
    raw.xref_stream(10, entries, 11, [(1, 1), (5, 1), (7, 1), (10, 1)], f'/Prev {first}')
    raw.write(path)


def make_leftover_files(directory):
    """Test-only files for the harness: each keeps bytes that are not part of the current document."""
    clean_info = f'<< /Title ({TITLE}) >>'
    author_info = f'<< /Title ({TITLE}) /Author ({MARKERS["author"]}) >>'

    # Strings that hold the word "stream" and a line end, before a compressed marker and before
    # the first cross-reference table. An update then replaces the Info and the metadata.
    raw = RawFile('1.4')
    raw.add_page_tree('<< /Type /Catalog /Pages 2 0 R /Metadata 6 0 R >>', ' /Annots [7 0 R]')
    raw.add(5, f'<< /Title ({TITLE}) /Subject (Notes from the live stream\nand more) >>')
    raw.add(6, '<< /Type /Metadata /Subtype /XML /Filter /FlateDecode /Length LEN >>', flate(creator_xmp()))
    raw.add(7, '<< /Type /Annot /Subtype /Text /Rect [72 700 92 720] /Contents (Watch the stream\nagain later) >>')
    first = raw.xref_table(range(1, 8), 8)
    raw.add(5, clean_info)
    raw.add(6, '<< /Type /Metadata /Subtype /XML /Length 0 >>', b'')
    raw.xref_table([5, 6], 8, first)
    raw.write(directory / 'stream-keyword-in-string.pdf')

    # Two revisions behind a first object that claims the file is linearized.
    raw = RawFile('1.4')
    raw.add(6, '<< /Linearized 1 /L 0000000 /H [0 0] /O 3 /E 0 /N 1 /T 0 >>')
    raw.add_page_tree()
    raw.add(5, author_info)
    first = raw.xref_table(range(1, 7), 7)
    raw.add(5, clean_info)
    raw.xref_table([5], 7, first)
    forged = raw.buffer.getvalue()
    forged = forged.replace(b'/L 0000000 ', b'/L %07d ' % len(forged))
    (directory / 'forged-linearization.pdf').write_bytes(forged)

    # One revision whose table points at a new Info, with the old one still in the bytes.
    raw = RawFile('1.4')
    raw.add_page_tree()
    raw.add(5, author_info)
    raw.add(5, clean_info)
    raw.xref_table(range(1, 6), 6)
    raw.write(directory / 'orphaned-objects.pdf')

    # An object the table lists and nothing refers to.
    raw = RawFile('1.4')
    raw.add_page_tree()
    raw.add(5, clean_info)
    raw.add(6, f'<< /Author ({MARKERS["author"]}) >>')
    raw.xref_table(range(1, 7), 7)
    raw.write(directory / 'unreferenced-object.pdf')

    # An object stream that still holds an old copy of the Info, next to a member in use.
    raw = RawFile()
    preferences = '<< /DisplayDocTitle true >>'
    header = f'7 0 9 {len(author_info) + 1} '
    raw.add_page_tree('<< /Type /Catalog /Pages 2 0 R /ViewerPreferences 9 0 R >>')
    raw.add(6, f'<< /Type /ObjStm /N 2 /First {len(header)} /Filter /FlateDecode /Length LEN >>', flate(f'{header}{author_info} {preferences}'.encode()))
    raw.add(7, clean_info)
    table = raw.buffer.tell()
    entries = [(0, 0, 255)] + [(1, raw.offsets[number], 0) for number in range(1, 5)]
    entries += [(0, 0, 0), (1, raw.offsets[6], 0), (1, raw.offsets[7], 0), (1, table, 0), (2, 6, 1)]
    raw.xref_stream(8, entries, 10, [(0, 10)], '')
    raw.write(directory / 'dead-object-stream-member.pdf')

    # A comment inside an object.
    raw = RawFile('1.4')
    raw.add_page_tree()
    raw.add(5, f'<< /Title ({TITLE}) % {MARKERS["author"]}\n>>')
    raw.xref_table(range(1, 6), 6)
    raw.write(directory / 'comment-in-object.pdf')

    # A stream whose /Length is wrong. Readers recover it up to `endstream`, and nothing else is left.
    text = page_text(body_text(1))
    raw = RawFile('1.4')
    raw.add_page_tree(contents=('<< /Length 0 >>', text))
    raw.add(5, clean_info)
    raw.xref_table(range(1, 6), 6)
    raw.write(directory / 'wrong-stream-length.pdf')

    # The same, with more bytes after the `endstream` a reader recovers to.
    raw = RawFile('1.4')
    raw.add_page_tree(contents=('<< /Length 0 >>', text + f'endstream\n({MARKERS["author"]})'.encode()))
    raw.add(5, clean_info)
    raw.xref_table(range(1, 6), 6)
    raw.write(directory / 'bytes-after-endstream.pdf')


def make_exiftool_files(directory):
    """Test-only files exiftool can't read as they are, each holding a marker.

    A reader that stopped at a warning, or at nothing, would take them for clean files. qpdf
    reads them all, so the QDF view shows what exiftool misses.
    """
    clean_info = f'<< /Title ({TITLE}) >>'

    # Cross-reference entries of 19 bytes (a single line feed), which exiftool rejects.
    raw = RawFile('1.4')
    raw.add_page_tree()
    raw.add(5, f'<< /Title ({TITLE}) /Author ({MARKERS["author"]}) >>')
    table = raw.buffer.tell()
    rows = '0 1\n0000000000 65535 f\n' + ''.join(f'{number} 1\n{raw.offsets[number]:010d} 00000 n\n' for number in range(1, 6))
    raw.buffer.write(f'xref\n{rows}trailer\n<< /Size 6 /Root 1 0 R /Info 5 0 R >>\nstartxref\n{table}\n%%EOF\n'.encode())
    raw.write(directory / 'exiftool-short-xref.pdf')

    def with_xmp(name, dictionary, data):
        raw = RawFile('1.4')
        raw.add_page_tree('<< /Type /Catalog /Pages 2 0 R /Metadata 6 0 R >>')
        raw.add(5, clean_info)
        raw.add(6, dictionary, data)
        raw.xref_table(range(1, 7), 7)
        raw.write(directory / name)

    packet = creator_xmp()

    # XMP behind a filter exiftool doesn't support.
    runs = b''.join(bytes([len(packet[at:at + 128]) - 1]) + packet[at:at + 128] for at in range(0, len(packet), 128)) + b'\x80'
    with_xmp('exiftool-runlength-xmp.pdf', '<< /Type /Metadata /Subtype /XML /Filter /RunLengthDecode /Length LEN >>', runs)

    # XMP with a PNG predictor whose rows use the Sub filter, which exiftool doesn't undo.
    columns = 32
    padded = packet + b' ' * (-len(packet) % columns)
    rows = b''
    for at in range(0, len(padded), columns):
        row = padded[at:at + columns]
        rows += b'\x01' + bytes([row[0]]) + bytes((row[index] - row[index - 1]) % 256 for index in range(1, columns))
    with_xmp(
        'exiftool-predictor-xmp.pdf',
        f'<< /Type /Metadata /Subtype /XML /Filter /FlateDecode /DecodeParms << /Predictor 15 /Columns {columns} >> /Length LEN >>',
        flate(rows),
    )

    # More than 100 KB of uncompressed XMP.
    with_xmp('exiftool-large-xmp.pdf', '<< /Type /Metadata /Subtype /XML /Length LEN >>', packet + b' ' * 120000)


def make_metadata_files(directory):
    """Test-only files for the metadata check, each with XMP the check has to judge for itself."""
    clean_info = f'<< /Title ({TITLE}) >>'
    dc = 'xmlns:dc="http://purl.org/dc/elements/1.1/"'
    creator = f'<dc:creator><rdf:Seq><rdf:li>{MARKERS["xmp_creator"]}</rdf:li></rdf:Seq></dc:creator>'

    def packet(*descriptions, close=True, about=''):
        return (
            '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            + ''.join(f'<rdf:Description rdf:about="{about}" {namespaces}>{body}</rdf:Description>' for namespaces, body in descriptions)
            + ('</rdf:RDF></x:xmpmeta>' if close else '</rdf:RDF>')
        ).encode()

    def write(name, data, dictionary='<< /Type /Metadata /Subtype /XML /Length LEN >>', catalog_metadata=True, page_entries=''):
        raw = RawFile('1.4')
        catalog = '<< /Type /Catalog /Pages 2 0 R' + (' /Metadata 6 0 R' if catalog_metadata else '') + ' >>'
        raw.add_page_tree(catalog, page_entries)
        raw.add(5, clean_info)
        raw.add(6, dictionary, data)
        raw.xref_table(range(1, 7), 7)
        raw.write(directory / name)

    # A packet that isn't well-formed.
    write('metadata-malformed-xmp.pdf', packet((dc, creator), close=False))
    # Two descriptions: a creator, then an empty one that a reader taking the last value would show.
    write('metadata-two-descriptions.pdf', packet((dc, creator), (dc, '<dc:creator><rdf:Seq><rdf:li></rdf:li></rdf:Seq></dc:creator>')))
    # A metadata stream without a subtype.
    write('metadata-no-subtype.pdf', packet((dc, creator)), '<< /Type /Metadata /Length LEN >>')
    # An XMP stream that the page links to and the catalog doesn't.
    write('metadata-unlinked-xmp.pdf', packet((dc, creator)), catalog_metadata=False, page_entries=' /Metadata 6 0 R')
    # A stream that is XMP by its data only: no type, no subtype.
    write('metadata-untyped-xmp.pdf', packet((dc, creator)), '<< /Length LEN >>', catalog_metadata=False, page_entries=' /Extra 6 0 R')
    # A namespace that borrows the prefix of the PDF/A identification.
    fake = f'xmlns:pdfaid="http://example.com/not-the-pdfa-namespace/"'
    write('metadata-pdfaid-custom.pdf', packet((fake, f'<pdfaid:Author>{MARKERS["author"]}</pdfaid:Author>')))
    # Only allowed properties, with the PDF/A identification: nothing to report.
    allowed = f'{dc} xmlns:xmp="http://ns.adobe.com/xap/1.0/" xmlns:pdfaid="http://www.aiim.org/pdfa/ns/id/"'
    body = (
        f'<dc:title><rdf:Alt><rdf:li xml:lang="x-default">{TITLE}</rdf:li><rdf:li xml:lang="en-GB">{TITLE}</rdf:li></rdf:Alt></dc:title>'
        '<xmp:CreateDate>2024-01-02T03:04:05+00:00</xmp:CreateDate><pdfaid:part>1</pdfaid:part><pdfaid:conformance>A</pdfaid:conformance>'
    )
    write('metadata-allowed-only.pdf', packet((allowed, body)))
    # A catalog /Metadata that is not a stream.
    write('metadata-catalog-not-stream.pdf', None, '<< /Type /Metadata >>')
    # XMP in UTF-16 with a byte order mark, with no type, linked from a page by a key of its own.
    write('metadata-utf16-xmp.pdf', b'\xff\xfe' + packet((dc, creator)).decode().encode('utf-16-le'), '<< /Length LEN >>', catalog_metadata=False, page_entries=' /Extra 6 0 R')
    # XMP with other prefixes for the packet and for RDF, on a page and untyped.
    other = (
        '<m:xmpmeta xmlns:m="adobe:ns:meta/"><r:RDF xmlns:r="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
        f'<r:Description r:about="" {dc}>{creator.replace("rdf:", "r:")}</r:Description></r:RDF></m:xmpmeta>'
    ).encode()
    write('metadata-other-prefixes.pdf', other, '<< /Length LEN >>', catalog_metadata=False, page_entries=' /Extra 6 0 R')
    # RDF elements that hold a value straight under the description, and an RDF attribute with a value.
    write('metadata-rdf-value.pdf', packet((dc, f'<rdf:value>{MARKERS["xmp_creator"]}</rdf:value>')))
    write('metadata-rdf-bag-under-description.pdf', packet((dc, f'<rdf:Bag><rdf:li>{MARKERS["xmp_creator"]}</rdf:li></rdf:Bag>')))
    write('metadata-rdf-about.pdf', packet((dc, ''), about=MARKERS['xmp_creator']))
    # An xml:lang that is a marker, not a language tag.
    write('metadata-bad-language.pdf', packet((dc, f'<dc:title><rdf:Alt><rdf:li xml:lang="{MARKERS["xmp_creator"]}">{TITLE}</rdf:li></rdf:Alt></dc:title>')))


def make_structure_files(directory, tmp):
    """Test-only files with a marker in a dictionary that structure checks have to accept as-is."""
    clean_info = f'<< /Title ({TITLE}) >>'
    marker = f'({MARKERS["author"]})'

    def object_stream_file(name, stream_entries='', xref_entries=''):
        raw = RawFile()
        header = '7 0 '
        raw.add_page_tree()
        raw.add(6, f'<< /Type /ObjStm /N 1 /First {len(header)} {stream_entries} /Filter /FlateDecode /Length LEN >>', flate((header + clean_info).encode()))
        table = raw.buffer.tell()
        entries = [(0, 0, 255)] + [(1, raw.offsets[number], 0) for number in range(1, 5)]
        entries += [(0, 0, 0), (1, raw.offsets[6], 0), (2, 6, 0), (1, table, 0)]
        raw.xref_stream(8, entries, 9, [(0, 9)], xref_entries)
        raw.write(directory / name)

    object_stream_file('objstm-dict-string.pdf', stream_entries=f'/PieceInfo {marker}')
    object_stream_file('xref-stream-dict-string.pdf', xref_entries=f'/PieceInfo {marker}')
    object_stream_file('objstm-dict-id.pdf', stream_entries='/ID [(a) (b)]')

    # A linearized file whose /H points at the catalog, an ordinary object, instead of the hint stream.
    base = tmp / 'hint-base.pdf'
    save(build_base(), base)
    linearized = tmp / 'hint-linearized.pdf'
    qpdf_convert(base, linearized, '--linearize')
    data = linearized.read_bytes()
    hint = re.search(rb'/H \[\s*(\d+)\s+\d+\s*\]', data)
    catalog = re.search(rb'(?:^|\n)(\d+ 0 obj)\s*<<[^>]*?/Type /Catalog', data)
    width = len(hint.group(1))
    target = b'%0*d' % (width, catalog.start(1))
    if len(target) != width:
        raise SystemExit('linearization-hint-not-stream.pdf: the catalog offset does not fit in /H')
    data = data[:hint.start(1)] + target + data[hint.end(1):]
    (directory / 'linearization-hint-not-stream.pdf').write_bytes(data)


def image_xobject(pdf, compressed_xmp):
    packet = xmp_packet(
        IMAGE_MARKERS['image_creator'], IMAGE_MARKERS['image_tool'], IMAGE_MARKERS['image_tool'], IMAGE_MARKERS['image_tool']
    )
    pixel_data = bytes(value for y in range(4) for x in range(4) for value in (x * 60, y * 60, 128))
    image = pdf.make_stream(b'')
    image.write(flate(pixel_data), filter=Name.FlateDecode)
    image.Type = Name.XObject
    image.Subtype = Name.Image
    image.Width = 4
    image.Height = 4
    image.ColorSpace = Name.DeviceRGB
    image.BitsPerComponent = 8
    image.Metadata = xmp_stream(pdf, packet, compressed_xmp)
    return pdf.make_indirect(image)


def make_image_xmp(path, compressed=False):
    pdf = build_base()
    page = pdf.pages[0]
    page.Resources.XObject = Dictionary(Im0=image_xobject(pdf, compressed))
    page.Contents = pdf.make_indirect(flate_stream(pdf, page_text(body_text(1)) + b'q 100 0 0 100 72 560 cm /Im0 Do Q\n'))
    save(pdf, path)


def make_outlines(path):
    pdf = build_base(pages=3)
    with pdf.open_outline() as outline:
        third = pikepdf.OutlineItem('Section 1.1.1', 2)
        second = pikepdf.OutlineItem('Section 1.1', 1)
        second.children.append(third)
        first = pikepdf.OutlineItem('Chapter 1', 0)
        first.children.append(second)
        outline.root.extend([first, pikepdf.OutlineItem('Chapter 2', 2)])
    save(pdf, path)


def make_links(path):
    pdf = build_base(pages=2)
    first, second = pdf.pages[0], pdf.pages[1]
    uri = pdf.make_indirect(Dictionary(
        Type=Name.Annot, Subtype=Name.Link, Rect=[72, 600, 272, 620], Border=[0, 0, 0],
        A=Dictionary(S=Name.URI, URI=String('https://example.com/')),
    ))
    goto = pdf.make_indirect(Dictionary(
        Type=Name.Annot, Subtype=Name.Link, Rect=[72, 560, 272, 580], Border=[0, 0, 0],
        A=Dictionary(S=Name.GoTo, D=Array([second.obj, Name.Fit])),
    ))
    first.Annots = Array([uri, goto])
    save(pdf, path)


def make_forms(path):
    pdf = build_base()
    page = pdf.pages[0]
    font = page.Resources.Font.F1
    text_field = pdf.make_indirect(Dictionary(
        Type=Name.Annot, Subtype=Name.Widget, FT=Name.Tx, T=String('name'), V=String('Test value'),
        Rect=[72, 600, 272, 620], F=4, P=page.obj, DA=String('/F1 12 Tf 0 g'),
    ))
    checkbox = pdf.make_indirect(Dictionary(
        Type=Name.Annot, Subtype=Name.Widget, FT=Name.Btn, T=String('agree'), V=Name.Off, AS=Name.Off,
        Rect=[72, 560, 92, 580], F=4, P=page.obj,
    ))
    page.Annots = Array([text_field, checkbox])
    pdf.Root.AcroForm = Dictionary(
        Fields=Array([text_field, checkbox]), NeedAppearances=True,
        DA=String('/F1 12 Tf 0 g'), DR=Dictionary(Font=Dictionary(F1=font)),
    )
    save(pdf, path)


def make_tagged(path):
    def content(number):
        return (
            b'/P <</MCID 0>> BDC BT /F1 18 Tf 72 720 Td (Tagged heading) Tj ET EMC\n'
            b'/P <</MCID 1>> BDC BT /F1 12 Tf 72 690 Td (Test bed page 1 body text) Tj ET EMC\n'
        )

    pdf = build_base(content=content)
    page = pdf.pages[0]
    page.StructParents = 0
    root = pdf.make_indirect(Dictionary(Type=Name.StructTreeRoot))
    document = pdf.make_indirect(Dictionary(Type=Name.StructElem, S=Name.Document, P=root))
    heading = pdf.make_indirect(Dictionary(Type=Name.StructElem, S=Name.H1, P=document, Pg=page.obj, K=0))
    paragraph = pdf.make_indirect(Dictionary(Type=Name.StructElem, S=Name.P, P=document, Pg=page.obj, K=1))
    document.K = Array([heading, paragraph])
    root.K = document
    root.ParentTree = Dictionary(Nums=Array([0, Array([heading, paragraph])]))
    pdf.Root.StructTreeRoot = root
    pdf.Root.MarkInfo = Dictionary(Marked=True)
    pdf.Root.Lang = String('en-GB')
    save(pdf, path)


def make_embedded_file(path):
    pdf = build_base()
    pdf.attachments['attachment.txt'] = pikepdf.AttachedFileSpec(
        pdf, b'Embedded file body for the test bed.\n', mime_type='text/plain', description='Test attachment'
    )
    save(pdf, path)


def make_javascript(path):
    pdf = build_base()
    action = pdf.make_indirect(Dictionary(S=Name.JavaScript, JS=String("app.alert('Test bed');")))
    pdf.Root.Names = Dictionary(JavaScript=Dictionary(Names=Array([String('init'), action])))
    pdf.Root.OpenAction = action
    save(pdf, path)


def make_encrypted(path, tmp, user):
    base = tmp / 'encrypted-base.pdf'
    save(build_base(), base)
    qpdf('--encrypt', user, OWNER_PASSWORD, '256', '--', str(base), str(path))


def make_signed(path):
    from asn1crypto import keys as asn1_keys, x509 as asn1_x509
    from cryptography import x509
    from cryptography.hazmat.primitives import hashes, serialization
    from cryptography.hazmat.primitives.asymmetric import rsa
    from cryptography.x509.oid import NameOID
    from pyhanko.pdf_utils.incremental_writer import IncrementalPdfFileWriter
    from pyhanko.sign import fields, signers
    from pyhanko_certvalidator.registry import SimpleCertificateStore

    key = rsa.generate_private_key(public_exponent=65537, key_size=2048)
    name = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, 'Test Bed Signer')])
    now = datetime.datetime.now(datetime.timezone.utc)
    certificate = (
        x509.CertificateBuilder()
        .subject_name(name).issuer_name(name).public_key(key.public_key())
        .serial_number(x509.random_serial_number())
        .not_valid_before(now - datetime.timedelta(days=1)).not_valid_after(now + datetime.timedelta(days=3650))
        .sign(key, hashes.SHA256())
    )
    signer = signers.SimpleSigner(
        signing_cert=asn1_x509.Certificate.load(certificate.public_bytes(serialization.Encoding.DER)),
        signing_key=asn1_keys.PrivateKeyInfo.load(key.private_bytes(
            serialization.Encoding.DER, serialization.PrivateFormat.PKCS8, serialization.NoEncryption()
        )),
        cert_registry=SimpleCertificateStore(),
    )
    writer = IncrementalPdfFileWriter(io.BytesIO(classic_bytes(build_base())))
    output = signers.PdfSigner(
        signers.PdfSignatureMetadata(field_name='Signature1'),
        signer=signer,
        new_field_spec=fields.SigFieldSpec(sig_field_name='Signature1'),
    ).sign_pdf(writer)
    path.write_bytes(output.getvalue())


def make_junk_header(path):
    path.write_bytes(b'JUNK-BEFORE-HEADER 0123456789\r\n' + classic_bytes(build_base()))


def make_trailing_garbage(path):
    path.write_bytes(classic_bytes(build_base()) + b'\n' + b'TRAILING-GARBAGE ' * 64 + b'\n')


def make_damaged_xref(path):
    raw = classic_bytes(build_base())
    damaged = re.sub(
        rb'(\d{10}) (\d{5}) n ',
        lambda match: b'%010d %s n ' % (int(match.group(1)) + 13, match.group(2)),
        raw,
    )
    path.write_bytes(damaged)


def make_multipage_labels(path):
    pdf = build_base(pages=20)
    pdf.Root.PageLabels = Dictionary(Nums=Array([
        0, Dictionary(S=Name.r),
        4, Dictionary(S=Name.D, St=1),
        14, Dictionary(S=Name.D, P=String('A-'), St=1),
    ]))
    save(pdf, path)


def make_office_metadata(path):
    """Personal fields that office and imaging tools write, beyond the standard ones."""
    marks = OFFICE_MARKERS
    extra_info = [
        ('_AuthorEmail', marks['author_email']),
        ('_AuthorEmailDisplayName', marks['author_email_name']),
        ('Company', marks['company']),
        ('LastModifiedBy', marks['last_modified_by']),
    ]
    extra_xmp = (
        f'<xmpRights:Owner xmlns:xmpRights="http://ns.adobe.com/xap/1.0/rights/"><rdf:Bag><rdf:li>{marks["xmp_owner"]}</rdf:li></rdf:Bag></xmpRights:Owner>\n'
        f'<photoshop:CaptionWriter xmlns:photoshop="http://ns.adobe.com/photoshop/1.0/">{marks["caption_writer"]}</photoshop:CaptionWriter>\n'
    )
    save(build_base(extra_info=extra_info, extra_xmp=extra_xmp), path)


def make_annotations(path):
    """Markup annotations whose author (/T) is a marker, a popup that has one too, and a form field."""
    marks = ANNOTATION_MARKERS
    pdf = build_base()
    page = pdf.pages[0]
    note = pdf.make_indirect(Dictionary(
        Type=Name.Annot, Subtype=Name.Text, Rect=[72, 600, 92, 620], Name=Name.Note, F=4, P=page.obj,
        Contents=String('Note text'), T=String(marks['annotation_text']),
    ))
    popup = pdf.make_indirect(Dictionary(
        Type=Name.Annot, Subtype=Name.Popup, Rect=[100, 560, 250, 620], Parent=note, Open=False, F=28, P=page.obj,
        T=String(marks['annotation_popup']),
    ))
    note.Popup = popup
    highlight = pdf.make_indirect(Dictionary(
        Type=Name.Annot, Subtype=Name.Highlight, Rect=[72, 715, 300, 735], QuadPoints=[72, 735, 300, 735, 72, 715, 300, 715],
        C=[1, 1, 0], F=4, P=page.obj, Contents=String('Highlight text'), T=String(marks['annotation_highlight']),
    ))
    field = pdf.make_indirect(Dictionary(
        Type=Name.Annot, Subtype=Name.Widget, FT=Name.Tx, T=String('field_name'), Rect=[72, 500, 272, 520], F=4, P=page.obj,
    ))
    page.Annots = Array([note, popup, highlight, field])
    pdf.Root.AcroForm = Dictionary(Fields=Array([field]))
    save(pdf, path)


def info_dictionary():
    return '<< ' + ' '.join(f'/{key} ({value})' for key, value in info_entries()) + ' >>'


def make_objstm_endobj(path):
    """Object stream whose members each end with `endobj`, as some producers write them."""
    raw = RawFile()
    members = [
        (1, '<< /Type /Catalog /Pages 2 0 R /Metadata 5 0 R >>'),
        (2, '<< /Type /Pages /Kids [3 0 R] /Count 1 >>'),
        (3, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> >> >> >>'),
        (7, info_dictionary()),
    ]
    header, body = '', ''
    for number, value in members:
        header += f'{number} {len(body)} '
        body += f'{value}\nendobj\n'
    raw.add(4, '<< /Filter /FlateDecode /Length LEN >>', flate(page_text(body_text(1))))
    raw.add(5, '<< /Type /Metadata /Subtype /XML /Length LEN >>', document_xmp())
    raw.add(6, f'<< /Type /ObjStm /N {len(members)} /First {len(header)} /Filter /FlateDecode /Length LEN >>', flate((header + body).encode()))
    table = raw.buffer.tell()
    entries = [(0, 0, 255), (2, 6, 0), (2, 6, 1), (2, 6, 2)]
    entries += [(1, raw.offsets[number], 0) for number in (4, 5, 6)]
    entries += [(2, 6, 3), (1, table, 0)]
    raw.xref_stream(8, entries, 9, [(0, 9)], '')
    raw.write(path)


def make_xref_offset_zero(path, referenced=False):
    """Classic table with an object marked in use at offset 0, which is in the file nowhere.

    The page lists the object under /Annots when `referenced` is set, and nothing refers to it otherwise.
    """
    raw = RawFile('1.4')
    raw.add_page_tree(
        catalog='<< /Type /Catalog /Pages 2 0 R /Metadata 6 0 R >>',
        page_entries=' /Annots [7 0 R]' if referenced else '',
    )
    raw.add(5, info_dictionary())
    raw.add(6, '<< /Type /Metadata /Subtype /XML /Length LEN >>', document_xmp())
    raw.offsets[7] = 0
    raw.xref_table(range(1, 8), 8)
    raw.write(path)


def make_pdf20(path):
    save(build_base(), path, force_version='2.0')


# --- Verification of the bytes each variant is meant to have --------------------

def has(raw, *needles):
    return all(needle in raw for needle in needles)


CHECKS = {
    'office-metadata.pdf': lambda raw, qdf: has(raw, b'/_AuthorEmail', b'/LastModifiedBy', b'xmpRights:Owner', b'photoshop:CaptionWriter'),
    'annotations.pdf': lambda raw, qdf: has(qdf.encode('latin-1'), b'/Subtype /Text', b'/Subtype /Highlight', b'/Subtype /Popup', b'/Subtype /Widget'),
    'classic-xref.pdf': lambda raw, qdf: has(raw, b'\nxref\n') and b'/Type /XRef' not in raw and b'/ObjStm' not in raw and b'/Filter' not in metadata_dict(raw),
    'xmp-compressed.pdf': lambda raw, qdf: b'/Subtype /XML' in raw and b'/FlateDecode' in metadata_dict(raw) and MARKERS['xmp_creator'].encode() not in raw,
    'object-streams.pdf': lambda raw, qdf: has(raw, b'/Type /ObjStm', b'/Type /XRef') and b'\nxref\n' not in raw,
    'hybrid-xref.pdf': lambda raw, qdf: has(raw, b'\nxref\n', b'/XRefStm', b'/Type /ObjStm'),
    'linearized.pdf': lambda raw, qdf: b'/Linearized' in raw[:1024],
    'incremental-update.pdf': lambda raw, qdf: raw.count(b'%%EOF') == 2 and raw.count(b'/Prev') == 1 and b'Superseded title' in raw and MARKERS['xmp_creator'].encode() not in raw,
    'image-xmp.pdf': lambda raw, qdf: IMAGE_MARKERS['image_creator'].encode() in raw and b'/Subtype /Image' in raw,
    'image-xmp-compressed.pdf': lambda raw, qdf: IMAGE_MARKERS['image_creator'].encode() not in raw and IMAGE_MARKERS['image_creator'].encode() in qdf.encode('latin-1'),
    'outlines.pdf': lambda raw, qdf: has(qdf.encode('latin-1'), b'/Outlines', b'Section 1.1.1'),
    'links.pdf': lambda raw, qdf: has(qdf.encode('latin-1'), b'/Subtype /Link', b'/S /URI', b'/S /GoTo'),
    'forms.pdf': lambda raw, qdf: has(qdf.encode('latin-1'), b'/AcroForm', b'/FT /Tx', b'/FT /Btn'),
    'tagged.pdf': lambda raw, qdf: has(qdf.encode('latin-1'), b'/StructTreeRoot', b'/MarkInfo', b'/Lang'),
    'embedded-file.pdf': lambda raw, qdf: has(qdf.encode('latin-1'), b'/EmbeddedFiles', b'/EmbeddedFile'),
    'javascript.pdf': lambda raw, qdf: has(qdf.encode('latin-1'), b'/JavaScript', b'/JS'),
    'encrypted-owner.pdf': lambda raw, qdf: b'/Encrypt' in raw and b'/AESV3' in raw,
    'encrypted-user.pdf': lambda raw, qdf: b'/Encrypt' in raw and b'/AESV3' in raw,
    'signed.pdf': lambda raw, qdf: has(raw, b'/ByteRange', b'/Type /Sig') or has(raw, b'/ByteRange', b'/Sig'),
    'junk-header.pdf': lambda raw, qdf: raw.startswith(b'JUNK') and raw.find(b'%PDF-') > 0,
    'trailing-garbage.pdf': lambda raw, qdf: raw.rstrip().endswith(b'TRAILING-GARBAGE') and raw.count(b'%%EOF') == 1,
    'damaged-xref.pdf': lambda raw, qdf: raw.startswith(b'%PDF-') and b'\nxref\n' in raw,
    'multipage-labels.pdf': lambda raw, qdf: has(qdf.encode('latin-1'), b'/PageLabels') and qdf.count('/Type /Page\n') == 20,
    'pdf20.pdf': lambda raw, qdf: raw.startswith(b'%PDF-2.0'),
    'objstm-endobj.pdf': lambda raw, qdf: has(raw, b'/Type /ObjStm', b'/Type /XRef') and b'\nxref\n' not in raw and any(b'\nendobj\n' in body for body in inflated_streams(raw)),
    'xref-offset-zero.pdf': lambda raw, qdf: has(raw, b'\n7 1\n0000000000 00000 n \n') and b'7 0 R' not in raw,
    'xref-offset-zero-referenced.pdf': lambda raw, qdf: has(raw, b'\n7 1\n0000000000 00000 n \n', b'/Annots [7 0 R]'),
}

def metadata_dict(raw):
    match = re.search(rb'<<[^<>]*?/Type /Metadata[^<>]*?>>', raw)
    return match.group(0) if match else b''


PAGES = {'multipage-labels.pdf': 20, 'outlines.pdf': 3, 'links.pdf': 2}

FEATURES = {
    'classic-xref.pdf': [],
    'annotations.pdf': ['annotations', 'forms'],
    'office-metadata.pdf': [],
    'xmp-compressed.pdf': ['compressed_xmp'],
    'object-streams.pdf': ['object_streams'],
    'hybrid-xref.pdf': ['hybrid', 'object_streams'],
    'linearized.pdf': ['linearized'],
    'incremental-update.pdf': ['incremental'],
    'image-xmp.pdf': ['per_object_xmp'],
    'image-xmp-compressed.pdf': ['per_object_xmp', 'compressed_xmp'],
    'outlines.pdf': ['outlines'],
    'links.pdf': ['links'],
    'forms.pdf': ['forms'],
    'tagged.pdf': ['tagged'],
    'embedded-file.pdf': ['embedded_file'],
    'javascript.pdf': ['javascript'],
    'encrypted-owner.pdf': ['encrypted'],
    'encrypted-user.pdf': ['encrypted', 'encrypted_user'],
    'signed.pdf': ['signed', 'incremental', 'forms', 'signature'],
    'junk-header.pdf': ['junk_header'],
    'trailing-garbage.pdf': ['trailing_garbage'],
    'damaged-xref.pdf': ['damaged_xref'],
    'multipage-labels.pdf': ['page_labels'],
    'pdf20.pdf': ['pdf20'],
    'objstm-endobj.pdf': ['object_streams', 'objstm_endobj'],
    'xref-offset-zero.pdf': ['xref_offset_zero'],
    'xref-offset-zero-referenced.pdf': ['xref_offset_zero'],
}


def build_all(tmp):
    builders = {
        'classic-xref.pdf': lambda p: make_classic_xref(p),
        'annotations.pdf': lambda p: make_annotations(p),
        'office-metadata.pdf': lambda p: make_office_metadata(p),
        'xmp-compressed.pdf': lambda p: make_xmp_compressed(p),
        'object-streams.pdf': lambda p: make_object_streams(p, tmp),
        'hybrid-xref.pdf': lambda p: make_hybrid(p),
        'linearized.pdf': lambda p: make_linearized(p, tmp),
        'incremental-update.pdf': lambda p: make_incremental(p),
        'image-xmp.pdf': lambda p: make_image_xmp(p),
        'image-xmp-compressed.pdf': lambda p: make_image_xmp(p, compressed=True),
        'outlines.pdf': lambda p: make_outlines(p),
        'links.pdf': lambda p: make_links(p),
        'forms.pdf': lambda p: make_forms(p),
        'tagged.pdf': lambda p: make_tagged(p),
        'embedded-file.pdf': lambda p: make_embedded_file(p),
        'javascript.pdf': lambda p: make_javascript(p),
        'encrypted-owner.pdf': lambda p: make_encrypted(p, tmp, ''),
        'encrypted-user.pdf': lambda p: make_encrypted(p, tmp, USER_PASSWORD),
        'signed.pdf': lambda p: make_signed(p),
        'junk-header.pdf': lambda p: make_junk_header(p),
        'trailing-garbage.pdf': lambda p: make_trailing_garbage(p),
        'damaged-xref.pdf': lambda p: make_damaged_xref(p),
        'multipage-labels.pdf': lambda p: make_multipage_labels(p),
        'pdf20.pdf': lambda p: make_pdf20(p),
        'objstm-endobj.pdf': lambda p: make_objstm_endobj(p),
        'xref-offset-zero.pdf': lambda p: make_xref_offset_zero(p),
        'xref-offset-zero-referenced.pdf': lambda p: make_xref_offset_zero(p, referenced=True),
    }
    for name, build in builders.items():
        build(OUT / name)
    return list(builders)


def decrypted_qdf(path, password=''):
    result = qpdf('--qdf', '--object-streams=disable', '--decrypt', f'--password={password}', str(path), '-', check=False)
    return result.stdout.decode('latin-1')


def inflated_streams(raw):
    """The inflated body of every Flate stream in the file, including objects no longer referenced."""
    bodies = []
    for match in re.finditer(rb'stream\r?\n(.*?)\r?\nendstream', raw, re.DOTALL):
        try:
            bodies.append(zlib.decompress(match.group(1)))
        except zlib.error:
            pass
    return bodies


def verify(name, markers):
    path = OUT / name
    raw = path.read_bytes()
    if len(raw) > 50 * 1024:
        raise SystemExit(f'{name}: {len(raw)} bytes, over the 50 KB budget')
    qdf = decrypted_qdf(path, USER_PASSWORD if name == 'encrypted-user.pdf' else '')
    if not CHECKS[name](raw, qdf):
        raise SystemExit(f'{name}: the file does not have the structure this variant is meant to have')
    haystacks = [raw, qdf.encode('latin-1')] + inflated_streams(raw)
    present = [marker for marker in markers if any(marker.encode() in haystack for haystack in haystacks)]
    # pyHanko rewrites /Producer and pdf:Producer when it signs, so the signed file keeps fewer markers.
    if name != 'signed.pdf' and present != markers:
        raise SystemExit(f'{name}: markers missing: {sorted(set(markers) - set(present))}')
    if len(present) < 6:
        raise SystemExit(f'{name}: only {len(present)} markers found')
    if name == 'damaged-xref.pdf':
        # The xref offsets must be wrong, so a reader has to rebuild the table.
        if 'reconstruct' not in qpdf('--check', str(path), check=False).stderr.decode(errors='replace').lower():
            raise SystemExit(f'{name}: qpdf did not need to reconstruct the xref table')
    elif name != 'encrypted-user.pdf' and qpdf('--check', str(path), check=False).returncode not in (0, 3):
        raise SystemExit(f'{name}: qpdf --check reports errors')
    return present


def expected_markers(name):
    extra = IMAGE_MARKERS if name.startswith('image-xmp') else OFFICE_MARKERS if name == 'office-metadata.pdf' else ANNOTATION_MARKERS if name == 'annotations.pdf' else {}
    return list(MARKERS.values()) + list(extra.values())


def update_manifest(names, markers_by_name):
    existing = json.loads(MANIFEST.read_text()) if MANIFEST.exists() else []
    recorded = {entry['file']: entry for entry in existing}
    generated = []
    for name in names:
        file = f'generated/{name}'
        entry = {'file': file, 'features': FEATURES[name], 'markers': markers_by_name[name]}
        entry['text'] = [body_text(number) for number in range(1, PAGES.get(name, 1) + 1)]
        if name == 'encrypted-user.pdf':
            entry['password'] = USER_PASSWORD
        if 'expect' in recorded.get(file, {}):
            entry['expect'] = recorded[file]['expect']
        generated.append(entry)
    others = [entry for entry in existing if not entry['file'].startswith('generated/')]
    MANIFEST.write_text(json.dumps(sorted(generated, key=lambda e: e['file']) + others, indent=4) + '\n')


def main():
    if shutil.which('qpdf') is None:
        raise SystemExit('qpdf is required to generate the fixtures.')
    OUT.mkdir(parents=True, exist_ok=True)
    HARNESS.mkdir(parents=True, exist_ok=True)
    for stale in [*OUT.glob('*.pdf'), *HARNESS.glob('*.pdf')]:
        stale.unlink()
    make_superseded_leak(HARNESS / 'superseded-revision-leak.pdf')
    make_personal_fields(HARNESS / 'personal-fields.pdf')
    make_leftover_files(HARNESS)
    make_exiftool_files(HARNESS)
    make_metadata_files(HARNESS)
    with tempfile.TemporaryDirectory() as directory:
        make_revision_files(HARNESS, Path(directory))
        make_structure_files(HARNESS, Path(directory))
        names = build_all(Path(directory))
    markers_by_name = {}
    for name in names:
        markers_by_name[name] = verify(name, expected_markers(name))
        print(f'{name}: {(OUT / name).stat().st_size} bytes, {len(markers_by_name[name])} markers')
    update_manifest(names, markers_by_name)
    leak = (HARNESS / 'superseded-revision-leak.pdf').read_bytes()
    streams = inflated_streams(leak)
    if not all(any(marker.encode() in body for body in streams) for marker in (MARKERS['author'], MARKERS['xmp_creator'])):
        raise SystemExit('superseded-revision-leak.pdf: the markers are not in its compressed objects')
    if any(marker in decrypted_qdf(HARNESS / 'superseded-revision-leak.pdf') for marker in MARKERS.values()):
        raise SystemExit('superseded-revision-leak.pdf: qpdf --qdf still shows a marker')
    for name in ('forged-linearization.pdf', 'linearized-update-full-length.pdf'):
        if b'File is linearized' not in qpdf('--check', str(HARNESS / name), check=False).stdout:
            raise SystemExit(f'{name}: qpdf does not call the file linearized')


if __name__ == '__main__':
    sys.exit(main())
