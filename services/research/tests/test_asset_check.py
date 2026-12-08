"""scripts/asset_check.py must name the reasons a browser shows a blank page (tasks W-030, F-030)."""
import http.server
import importlib.util
import pathlib
import threading
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[3]
spec = importlib.util.spec_from_file_location("asset_check", ROOT / "scripts/asset_check.py")
asset_check = importlib.util.module_from_spec(spec)
spec.loader.exec_module(asset_check)

PROD_HTML = """<!DOCTYPE html><html><head>
<link rel="preconnect" href="https://fonts.bunny.net">
<link href="https://fonts.bunny.net/css?family=x" rel="stylesheet" />
<link rel="preload" as="style" href="{root}/build/assets/app-1.css" />
<link rel="modulepreload" href="{root}/build/assets/app-1.js" />
<link rel="stylesheet" href="{root}/build/assets/app-1.css" />
<script type="module" src="{root}/build/assets/app-1.js"></script>
<script>const Ziggy = {{}};</script>
</head><body><div id="app" data-page="{{}}"></div></body></html>"""
DEV_HTML = """<html><head><script type="module" src="http://0.0.0.0:5173/@vite/client"></script>
<script type="module" src="http://0.0.0.0:5173/resources/js/app.ts"></script></head><body><div id="app"></div></body></html>"""


class ExtractTest(unittest.TestCase):
    def test_collects_scripts_stylesheets_and_modulepreload_only(self):
        assets, has_root = asset_check.extract_assets(PROD_HTML.format(root=""))
        self.assertTrue(has_root)
        self.assertEqual(assets, [("style", "https://fonts.bunny.net/css?family=x"), ("script", "/build/assets/app-1.js"),
                                  ("style", "/build/assets/app-1.css"), ("script", "/build/assets/app-1.js")])

    def test_page_without_app_root(self):
        self.assertFalse(asset_check.extract_assets("<html><body><p>hi</p></body></html>")[1])


class ClassifyTest(unittest.TestCase):
    def test_http_asset_on_https_page_is_mixed_content(self):
        url, problems, same = asset_check.classify("https://memeos.local/login", "http://memeos.local/build/assets/app-1.js")
        self.assertEqual((url, problems, same), ("http://memeos.local/build/assets/app-1.js", ["mixed-content"], True))

    def test_relative_and_https_assets_are_fine(self):
        self.assertEqual(asset_check.classify("https://memeos.local/login", "/build/assets/app-1.js"),
                         ("https://memeos.local/build/assets/app-1.js", [], True))
        self.assertEqual(asset_check.classify("http://127.0.0.1:8000/login", "http://127.0.0.1:8000/build/a.js")[1], [])

    def test_vite_dev_server_urls(self):
        _, problems, _ = asset_check.classify("https://memeos.local/login", "http://0.0.0.0:5173/@vite/client")
        self.assertEqual(problems, ["vite-dev-server", "unroutable-host", "mixed-content"])
        _, problems, _ = asset_check.classify("https://memeos.local/login", "http://localhost:5173/resources/js/app.ts")
        self.assertEqual(problems, ["vite-dev-server", "localhost-asset"])
        _, problems, _ = asset_check.classify("http://localhost:8000/login", "http://localhost:5173/@vite/client")
        self.assertEqual(problems, ["vite-dev-server"])

    def test_external_https_asset_is_not_same_site(self):
        self.assertEqual(asset_check.classify("https://memeos.local/login", "https://fonts.bunny.net/css?family=x")[1:], ([], False))


class _Handler(http.server.BaseHTTPRequestHandler):
    routes = {}

    def do_GET(self):
        status, ctype, body = self.routes.get(self.path, (404, "text/plain", b"nope"))
        if callable(body):
            body = body(self.server.server_address[1])
        self.send_response(status)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *args):
        pass


class CheckOverHttpTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        page = lambda port: PROD_HTML.format(root=f"http://127.0.0.1:{port}").encode()
        _Handler.routes = {
            "/good": (200, "text/html; charset=utf-8", page),
            "/build/assets/app-1.js": (200, "application/javascript", b"console.log(1)"),
            "/build/assets/app-1.css": (200, "text/css", b"body{}"),
            "/html-instead-of-js": (200, "text/html", b'<div id="app"></div><script src="/spa-fallback.js"></script>'),
            "/spa-fallback.js": (200, "text/html", b"<html>login</html>"),
            "/missing-asset": (200, "text/html", b'<div id="app"></div><script src="/build/assets/gone.js"></script>'),
            "/no-js": (200, "text/html", b'<div id="app"></div>'),
            "/dev": (200, "text/html", DEV_HTML.encode()),
            "/boom": (500, "text/html", b"<h1>500</h1>"),
        }
        cls.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), _Handler)
        cls.base = f"http://127.0.0.1:{cls.server.server_address[1]}"
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown()
        cls.server.server_close()

    def codes(self, path):
        report = asset_check.check(self.base + path, timeout=5)
        return report, sorted({p["code"] for p in report["problems"]})

    def test_healthy_page(self):
        report, codes = self.codes("/good")
        self.assertEqual(codes, [])
        self.assertTrue(report["ok"])
        self.assertEqual([a["status"] for a in report["assets"] if a["same_site"]], [200, 200, 200])
        self.assertEqual(asset_check.main([self.base + "/good"]), 0)

    def test_html_served_instead_of_javascript(self):
        self.assertEqual(self.codes("/html-instead-of-js")[1], ["asset-type"])

    def test_missing_asset(self):
        self.assertEqual(self.codes("/missing-asset")[1], ["asset-status"])

    def test_page_without_scripts(self):
        self.assertEqual(self.codes("/no-js")[1], ["no-js-entry"])

    def test_dev_server_markup_is_reported_without_fetching(self):
        report, codes = self.codes("/dev")
        self.assertEqual(codes, ["unroutable-host", "vite-dev-server"])
        self.assertEqual([a["status"] for a in report["assets"]], [None, None])

    def test_error_page_and_exit_codes(self):
        self.assertIn("page-status", self.codes("/boom")[1])
        self.assertEqual(asset_check.main([self.base + "/boom"]), 1)
        self.assertEqual(asset_check.main(["http://127.0.0.1:1/nothing", "--timeout", "2"]), 2)

    def test_mixed_content_is_detected_from_the_proxy_point_of_view(self):
        # what the owner's browser gets: https page whose HTML still carries http asset URLs
        html = PROD_HTML.format(root="http://memeos.local").encode()

        def fake(url, insecure, timeout):
            assert url == "https://memeos.local/login", "blocked assets must not be fetched"
            return {"status": 200, "type": "text/html", "bytes": len(html), "final_url": url, "body": html}

        report = asset_check.check("https://memeos.local/login", fetcher=fake)
        self.assertFalse(report["ok"])
        self.assertEqual(sorted({p["code"] for p in report["problems"]}), ["mixed-content"])
        self.assertIn("mixed-content", asset_check.render(report))


if __name__ == "__main__":
    unittest.main()
