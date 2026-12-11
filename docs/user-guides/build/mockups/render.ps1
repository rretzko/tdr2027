# Renders adjudicate-page.html to docs/user-guides/adjudicate-page-mockup.png
# at 2x with headless Edge, then trims the white space around it.
# Run from PowerShell (Edge writes nothing when started from Git Bash):
#   powershell -File docs/user-guides/build/mockups/render.ps1
$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot
$guides = Resolve-Path (Join-Path $here '..\..')
$html = Join-Path $here 'adjudicate-page.html'
$raw = Join-Path $here 'adjudicate-page-raw.png'
$out = Join-Path $guides 'adjudicate-page-mockup.png'
$edge = 'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe'

if (Test-Path $raw) { Remove-Item $raw }
$url = 'file:///' + ($html -replace '\\', '/')
Start-Process -FilePath $edge -Wait -ArgumentList '--headless', '--disable-gpu', '--hide-scrollbars',
    "--user-data-dir=$(Join-Path $here '..\previews\edge')", '--force-device-scale-factor=2',
    '--window-size=740,1000', "--screenshot=$raw", $url
if (-not (Test-Path $raw)) { throw 'Edge did not write the screenshot' }

# Crop to the page's border box (the first and last non-white pixels).
python -c "import sys; from PIL import Image, ImageChops; im = Image.open(sys.argv[1]).convert('RGB'); bg = Image.new('RGB', im.size, (255, 255, 255)); box = ImageChops.difference(im, bg).getbbox(); im.crop(box).save(sys.argv[2], optimize=True); print(im.crop(box).size)" $raw $out
Remove-Item $raw
