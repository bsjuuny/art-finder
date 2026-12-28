// 합성 노드와 소스 검사만 한다. 외부 호출 없음.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createRequire } from 'node:module';

const read = (file) => fs.readFileSync(new URL('../' + file, import.meta.url), 'utf8');

// HTML 파서는 쓰지 않는다. 파서가 만들 법한 공격용 노드를 직접 만들어 허용 목록 변환만 시험한다.
const require = createRequire(import.meta.url);
const ts = require('typescript');
const { createElement } = require('react');
const { renderToStaticMarkup } = require('react-dom/server');

const { outputText } = ts.transpileModule(read('src/components/SafeHtml.tsx'), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
});
const module_ = { exports: {} };
new Function('require', 'module', 'exports', outputText)(require, module_, module_.exports);
const SafeHtml = module_.exports.default;

const XHTML = 'http://www.w3.org/1999/xhtml';
const text = (value) => ({ nodeType: 3, textContent: value, childNodes: [] });
const el = (localName, attrs = {}, children = [], namespaceURI = XHTML) => ({
  nodeType: 1, localName, namespaceURI, childNodes: children, getAttribute: (name) => attrs[name] ?? null,
});
function render(...children) {
  globalThis.Node = { TEXT_NODE: 3, ELEMENT_NODE: 1 };
  globalThis.DOMParser = class { parseFromString() { return { body: el('body', {}, children) }; } };
  return renderToStaticMarkup(createElement(SafeHtml, { html: '' }));
}

test('attack nodes lose scripts, event attributes, styles and unsafe URLs', () => {
  const out = render(
    el('script', {}, [text('alert(1)')]),
    el('iframe', { src: 'https://example.invalid/' }),
    el('svg', {}, [el('a', { href: 'https://example.invalid/' })], 'http://www.w3.org/2000/svg'),
    el('img', { src: 'javascript:alert(2)', onerror: 'alert(3)' }),
    el('img', { src: 'x', onerror: 'alert(4)' }),
    el('a', { href: 'javascript:alert(5)' }, [text('a')]),
    el('a', { href: ' JaVa\nScRiPt:alert(6)' }, [text('b')]),
    el('a', { href: 'data:text/html,x' }, [text('c')]),
    el('a', { href: '/relative' }, [text('d')]),
    el('p', { style: 'position:fixed', onclick: 'alert(7)' }, [text('<img src=x onerror=alert(8)>')]),
    el('font', { onmouseover: 'alert(9)' }, [text('e')]),
  );
  assert.equal(out, '<div><a>a</a><a>b</a><a>c</a><a>d</a><p>&lt;img src=x onerror=alert(8)&gt;</p>e</div>');
});

test('images, links and tables are kept', () => {
  const out = render(
    el('img', { src: 'https://example.invalid/a.png', alt: '포스터', onload: 'alert(1)' }),
    el('a', { href: 'https://example.invalid/', onclick: 'alert(2)' }, [text('안내')]),
    el('table', {}, [el('tbody', {}, [el('tr', {}, [el('td', { colspan: '2' }, [text('칸')])])])]),
  );
  assert.match(out, /<img src="https:\/\/example\.invalid\/a\.png" alt="포스터" loading="lazy" referrerPolicy="no-referrer"\/>/i);
  assert.match(out, /<a href="https:\/\/example\.invalid\/" target="_blank" rel="noopener noreferrer nofollow">안내<\/a>/);
  assert.match(out, /<td colSpan="2">칸<\/td>/i);
  assert.doesNotMatch(out, /alert/);
});

test('external content is not inserted as HTML', () => {
  assert.doesNotMatch(read('src/components/SafeHtml.tsx'), /dangerouslySetInnerHTML|\.innerHTML/);
});

// PHP 실행 환경이 없어 소스의 설정만 확인한다.
test('PHP proxies verify TLS, send no wildcard CORS, limit calls and hide upstream errors', () => {
  for (const file of ['public/proxy.php', 'public/naver_proxy.php']) {
    const php = read(file);
    assert.doesNotMatch(php, /SSL_VERIFYPEER,\s*false|SSL_VERIFYHOST,\s*(false|0)/, file);
    assert.doesNotMatch(php, /Access-Control-Allow-Origin/, file);
    assert.match(php, /proxy_over_limit\('[a-z_]+', \d+, \$__dayLimit\)/, file);
    assert.doesNotMatch(php, /(echo|json_encode\()[^\n]*\$error/, file);
  }
  assert.doesNotMatch(read('public/naver_proxy.php'), /FOLLOWLOCATION, true/);
});

test('footer links to the privacy notice', () => {
  assert.match(read('src/app/page.tsx'), /href="\/privacy\.html"/);
});
