# Sphinx configuration of the documentation, published on Read the Docs.
# The pages are Markdown files (MyST). Build locally with:
#   docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/app -w /app python:3.13-slim sh -c \
#     'pip install -q --user -r docs/requirements.txt && python -m sphinx -W --keep-going docs docs/_build/html'

project = 'Turnout OpenTelemetry'
author = 'Tibor Kotosz'
copyright = 'Tibor Kotosz'

extensions = ['myst_parser']
source_suffix = {'.md': 'markdown'}
exclude_patterns = ['_build']

# headings get anchors, so pages can link to sections: [text](spans.md#the-limit)
myst_heading_anchors = 3

# PHP fragments without `<?php` are highlighted too
highlight_options = {'php': {'startinline': True}}

html_theme = 'shibuya'
html_title = 'Turnout OpenTelemetry'
html_theme_options = {'github_url': 'https://github.com/tkotosz/turnout-opentelemetry'}
