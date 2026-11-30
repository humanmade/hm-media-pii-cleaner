#!/usr/bin/env bash
#
# Download third-party PDFs for the external sweep into tests/corpus/external/.
#
# The files are downloaded, never committed and never redistributed. Both
# sources are pinned to a commit SHA so a run can be repeated.
#
# Usage: tests/corpus/fetch-external.sh
#   FORCE=1 downloads again even when the files are already there.

set -euo pipefail

cd "$(dirname "$0")"

out="external"

# py-pdf/sample-files (CC BY-SA 4.0): the whole repository.
py_pdf_sha="80d67b91f3e28909756ca7807bbe8f43b599d12f"

# mozilla/pdf.js test/pdfs: malformed and unusual files. Only real .pdf files, not the .link stubs.
pdfjs_sha="9e2f31c8438ce32e38c4ef686c4698778315e708"
pdfjs_files=(
	Pages-tree-refs.pdf
	annotation-fileattachment.pdf
	annotation-line-without-appearance-empty-Rect.pdf
	attachment.pdf
	bad-PageLabels.pdf
	checkbox-bad-appearance.pdf
	empty.pdf
	empty_protected.pdf
	encrypted-attachment.pdf
	extractPages_null_in_array.pdf
	file_pdfjs_form.pdf
	helloworld-bad.pdf
	js-authors.pdf
	labelled_pages.pdf
	multiple-filters-length-zero.pdf
	named_dest_collision_for_editor.pdf
	nested_outline.pdf
	operator_list_cycle.pdf
	outline_goto_action.pdf
	pdfjsbad1586.pdf
	scan-bad.pdf
	signed_verified.pdf
	structure_form_xobject_mcid.pdf
	structure_no_parent_tree.pdf
	structure_simple.pdf
	tagged_stamp.pdf
	xfa_issue14315.pdf
	xfa_issue22023.pdf
	xfa_without_dr_fonts.pdf
	xref_command_missing.pdf
)

if [ "${FORCE:-}" = "1" ]; then
	rm -rf "$out"
fi

mkdir -p "$out/py-pdf-sample-files" "$out/pdfjs"

if [ -z "$(ls -A "$out/py-pdf-sample-files")" ]; then
	echo "Downloading py-pdf/sample-files at $py_pdf_sha"
	curl -sSfL "https://codeload.github.com/py-pdf/sample-files/tar.gz/$py_pdf_sha" \
		| tar -xz --strip-components=1 -C "$out/py-pdf-sample-files"
fi

for file in "${pdfjs_files[@]}"; do
	if [ ! -s "$out/pdfjs/$file" ]; then
		echo "Downloading pdf.js $file"
		curl -sSfL -o "$out/pdfjs/$file" "https://raw.githubusercontent.com/mozilla/pdf.js/$pdfjs_sha/test/pdfs/$file"
	fi
done

echo "py-pdf/sample-files: $(find "$out/py-pdf-sample-files" -iname '*.pdf' | wc -l | tr -d ' ') PDFs"
echo "pdf.js: $(find "$out/pdfjs" -iname '*.pdf' | wc -l | tr -d ' ') PDFs"
