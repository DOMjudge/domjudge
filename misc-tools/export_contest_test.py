#!/usr/bin/env python3

'''
Tests for export-contest.

Run from this directory with: python3 -m unittest export_contest_test

Part of the DOMjudge Programming Contest Jury System and licensed
under the GNU GPL. See README and COPYING for details.
'''

import contextlib
import importlib.machinery
import importlib.util
import io
import json
import os
import stat
import sys
import tempfile
import types
import unittest
import zipfile
from pathlib import Path

TOOLS_DIR = os.path.dirname(os.path.abspath(__file__))

api_responses = {}
added_headers = {}


def fake_add_header(header: str) -> None:
    if ':' not in header:
        raise ValueError(f"Invalid header '{header}': expected 'Name: Value' format.")
    name, value = header.split(':', 1)
    name = name.strip()
    if not name:
        raise ValueError(f"Invalid header '{header}': header name can not be empty.")
    added_headers[name] = value.strip()


def fake_do_api_request(name, method='GET', jsonData=None, decode=True):
    if name not in api_responses:
        raise AssertionError(f'Unexpected API request: {name}')
    val = api_responses[name]
    if decode:
        return json.loads(val) if isinstance(val, (bytes, str)) else val
    return val if isinstance(val, bytes) else json.dumps(val).encode('utf-8')


def load_script():
    dj_utils = types.ModuleType('dj_utils')
    dj_utils.__dict__.update(
        confirm=lambda message, default: default,
        do_api_request=fake_do_api_request,
        add_header=fake_add_header,
        headers=added_headers,
        domjudge_webapp_folder_or_api_url='',
    )
    sys.modules['dj_utils'] = dj_utils
    loader = importlib.machinery.SourceFileLoader('export_contest', os.path.join(TOOLS_DIR, 'export-contest.in'))
    spec = importlib.util.spec_from_loader('export_contest', loader)
    assert spec is not None
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


export_contest = load_script()


def make_problem_zip() -> bytes:
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, 'w') as zf:
        zf.writestr('problem.yaml', 'name: Hello World\ntype: pass-fail\n')
        zf.writestr('domjudge-problem.ini', "timelimit='5'\n")
        zf.writestr('submissions/accepted/s1/hello.py', 'print("hello")\n')

        exec_info = zipfile.ZipInfo('output_validators/v/run')
        exec_info.external_attr = 0o100755 << 16
        zf.writestr(exec_info, '#!/bin/sh\nexit 42\n')
    return buf.getvalue()


class TestExportContest(unittest.TestCase):
    def setUp(self):
        api_responses.clear()
        added_headers.clear()
        api_responses.update({
            'user': {'username': 'admin', 'roles': ['admin', 'jury']},
            'contests/demo/contest-yaml': b'id: demo\nname: Demo Contest\n',
            'contests/demo': {
                'id': 'demo',
                'name': 'Demo Contest',
                'banner': [{'href': 'contests/demo/banner', 'filename': 'banner.png'}],
                'problemset': [{'href': 'contests/demo/problemset', 'filename': 'problemset.pdf'}],
            },
            'contests/demo/banner': b'PNGDATA',
            'contests/demo/problemset': b'%PDF-1.4',
            'contests/demo/problems': [
                {'id': 'hello', 'label': 'A', 'name': 'Hello World'},
            ],
            'contests/demo/problems/hello/export': make_problem_zip(),
            'contests/demo/groups': [{'id': '3', 'name': 'Participants'}],
            'contests/demo/organizations': [
                {
                    'id': 'inst1',
                    'name': 'University',
                    'logo': [{'href': 'contests/demo/organizations/inst1/logo', 'filename': 'logo.svg'}],
                },
            ],
            'contests/demo/organizations/inst1/logo': b'<svg/>',
            'contests/demo/teams': [
                {
                    'id': 't1',
                    'name': 'Team 1',
                    'photo': [{'href': 'contests/demo/teams/t1/photo', 'filename': 'photo.jpg'}],
                },
            ],
            'contests/demo/teams/t1/photo': b'JPGDATA',
            'contests/demo/accounts': [{'id': 'u1', 'username': 'team1', 'type': 'team'}],
            'contests/demo/awards': [{'id': 'winner'}],
            'contests/demo/balloons': [],
            'contests/demo/clarifications': [],
            'contests/demo/judgements': [],
            'contests/demo/languages': [{'id': 'python3'}],
            'contests/demo/scoreboard': {'rows': []},
            'contests/demo/submissions': [
                {
                    'id': 's42',
                    'files': [{'href': 'contests/demo/submissions/s42/files', 'mime': 'application/zip'}],
                },
            ],
            'contests/demo/submissions/s42/files': b'SUBZIP',
            'contests/demo/event-feed?stream=false': b'{"type":"contest"}\n',
        })

    def test_full_export_all(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp)
            with contextlib.redirect_stdout(io.StringIO()):
                export_contest.main(['-c', 'demo', '-o', str(out), '-y', '--all'])

            self.assertEqual((out / 'contest.yaml').read_bytes(), b'id: demo\nname: Demo Contest\n')
            self.assertEqual((out / 'contest' / 'banner.png').read_bytes(), b'PNGDATA')
            self.assertEqual((out / 'problemset.pdf').read_bytes(), b'%PDF-1.4')

            problems = json.loads((out / 'problems.json').read_text())
            self.assertEqual([p['id'] for p in problems], ['hello'])
            self.assertTrue((out / 'hello' / 'problem.yaml').is_file())
            self.assertTrue((out / 'hello' / 'submissions' / 'accepted' / 's1' / 'hello.py').is_file())

            validator = out / 'hello' / 'output_validators' / 'v' / 'run'
            self.assertTrue(validator.is_file())
            self.assertTrue(validator.stat().st_mode & stat.S_IXUSR)

            self.assertTrue((out / 'groups.json').is_file())
            self.assertTrue((out / 'organizations.json').is_file())
            self.assertEqual((out / 'organizations' / 'inst1' / 'logo.svg').read_bytes(), b'<svg/>')
            self.assertTrue((out / 'teams.json').is_file())
            self.assertEqual((out / 'teams' / 't1' / 'photo.jpg').read_bytes(), b'JPGDATA')
            self.assertTrue((out / 'accounts.json').is_file())
            for endpoint in (
                'awards', 'balloons', 'clarifications', 'judgements', 'languages', 'scoreboard', 'submissions'
            ):
                self.assertTrue((out / f'{endpoint}.json').is_file())
            self.assertEqual((out / 'event-feed.ndjson').read_bytes(), b'{"type":"contest"}\n')
            self.assertEqual((out / 'submissions' / 's42' / 'files.zip').read_bytes(), b'SUBZIP')

    def test_default_export_skips_teams_and_accounts(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp)
            with contextlib.redirect_stdout(io.StringIO()):
                export_contest.main(['-c', 'demo', '-o', str(out), '-y'])

            self.assertTrue((out / 'contest.yaml').is_file())
            self.assertTrue((out / 'problems.json').is_file())
            self.assertTrue((out / 'hello' / 'problem.yaml').is_file())
            self.assertFalse((out / 'groups.json').exists())
            self.assertFalse((out / 'organizations.json').exists())
            self.assertFalse((out / 'teams.json').exists())
            self.assertFalse((out / 'accounts.json').exists())
            self.assertFalse((out / 'awards.json').exists())
            self.assertFalse((out / 'event-feed.ndjson').exists())
            self.assertFalse((out / 'submissions').exists())

    def test_problemset_filename_mapping(self):
        self.assertEqual(export_contest.problemset_filename('problemset.pdf'), 'problemset.pdf')
        self.assertEqual(export_contest.problemset_filename('problemset.html'), 'contest.html')
        self.assertEqual(export_contest.problemset_filename('problemset.txt'), 'contest.txt')

    def test_extract_problem_zip_blocks_path_traversal(self):
        buf = io.BytesIO()
        with zipfile.ZipFile(buf, 'w') as zf:
            zf.writestr('../escape.txt', 'bad')

        with tempfile.TemporaryDirectory() as tmp:
            with self.assertRaises(ValueError):
                export_contest.extract_problem_zip(buf.getvalue(), Path(tmp) / 'prob')

    def test_is_safe_path_component(self):
        self.assertTrue(export_contest.is_safe_path_component('hello-world_1.0'))
        self.assertFalse(export_contest.is_safe_path_component('..'))
        self.assertFalse(export_contest.is_safe_path_component('.'))
        self.assertFalse(export_contest.is_safe_path_component('../foo'))
        self.assertFalse(export_contest.is_safe_path_component('a/b'))

    def test_custom_headers_flag(self):
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp)
            with contextlib.redirect_stdout(io.StringIO()):
                export_contest.main([
                    '-c', 'demo',
                    '-o', str(out),
                    '-y',
                    '-H', 'X-ICPC-Secret: mysecret',
                    '--header', 'X-Extra: foo:bar',
                ])
            self.assertEqual(added_headers, {
                'X-ICPC-Secret': 'mysecret',
                'X-Extra': 'foo:bar',
            })

    def test_invalid_header_exits(self):
        with contextlib.redirect_stderr(io.StringIO()):
            with self.assertRaises(SystemExit) as cm:
                export_contest.main(['-c', 'demo', '-y', '-H', 'NoColonHere'])
            self.assertEqual(cm.exception.code, 1)


if __name__ == '__main__':
    unittest.main()
