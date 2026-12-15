#!/usr/bin/env python3
"""جرد إجراءات المنصّة من الكود الفعلي — لا من قائمة مكتوبة.

يقرأ مخرَج `php artisan route:list --json`، ويصنّف كل مسار مغيّر للحالة:
المجال، المتحكّم، الصلاحيات، وهل هو موصولٌ بسجلّ الحوكمة
(`OwnerDirectiveService` / `OwnerActionPolicy`) أم لا.

المخرجات:
  docs/owner-control/ACTION_INVENTORY.csv   — صفٌّ لكل مسار
  docs/owner-control/ACTION_INVENTORY.md    — ملخّص بالأعداد والفجوات

الاستعمال:
  php artisan route:list --json > /tmp/routes.json
  python3 scripts/owner-action-inventory.py /tmp/routes.json
"""
import csv
import json
import os
import re
import sys
from collections import Counter, defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
OUT_DIR = ROOT.parent / 'docs' / 'owner-control'
MUTATING = ('POST', 'PUT', 'PATCH', 'DELETE')
FROZEN_PREFIXES = ('merchant', 'merchant-web')


def controller_method(action: str):
    if '@' not in action:
        return None, None
    cls, method = action.split('@', 1)
    return cls, method


def controller_file(cls: str):
    rel = cls.replace('App\\', 'app\\').replace('\\', '/') + '.php'
    path = ROOT / rel
    return path if path.exists() else None


def method_body(path: Path, method: str) -> str:
    """نصّ الدالة تقريبًا: من تعريفها إلى أول `public function` بعدها."""
    if path is None:
        return ''
    src = path.read_text(encoding='utf-8', errors='replace')
    m = re.search(rf'function\s+{re.escape(method)}\s*\(', src)
    if not m:
        return ''
    start = src.rfind('\n', 0, m.start())
    nxt = re.search(r'\n\s*(?:public|protected|private)\s+function\s+\w+', src[m.end():])
    end = m.end() + nxt.start() if nxt else len(src)
    return src[start:end]


def action_keys(body: str):
    keys = set()
    for m in re.finditer(r"(?:verifyAction|assertActionCurrent|verify|assertCurrent|assertSolo)"
                         r"\(\s*[^,]+,\s*'([^']+)'", body):
        keys.add(m.group(1))
    for m in re.finditer(r"'(review|approval|service|charity|operation|profile|security|treasury)\."
                         r"\$?\w*\.?'?\w*", body):
        keys.add(m.group(0).strip("'"))
    return sorted(keys)


SERVICE_CLASS = re.compile(r'\b([A-Z][A-Za-z0-9]*(?:Service|Policy|Control|Registry|Boundary))\b')


def service_markers(body: str) -> str:
    """خطوة واحدة في الرسم: هل الخدمة التي يستدعيها المتحكّم تمرّ بالحوكمة؟

    القياس على المتحكّم وحده يُنتج «غير موصول» كاذبًا حين تكون الحوكمة في
    `CharityService` أو `PlatformTreasuryService`. والوثيقة تنصّ ألّا يُعتمد
    grep وحده — فهذا مؤشّر أوّليّ يُراجع يدويًّا، لا إثبات تغطية.
    """
    found = []
    for name in set(SERVICE_CLASS.findall(body)):
        for base in ('app/Services', 'app/Support', 'app/Services/Admin', 'app/Services/Kyc'):
            p = ROOT / base / f'{name}.php'
            if p.exists():
                src = p.read_text(encoding='utf-8', errors='replace')
                if re.search(r'OwnerDirectiveService|verifyAction|assertActionCurrent|assertFundedIssuance', src):
                    found.append(f'{name}:directive')
                elif re.search(r'OwnerActionPolicy|assertSolo|permitsSolo|FourEyesService', src):
                    found.append(f'{name}:policy')
                break
    return ' '.join(sorted(set(found)))


def wiring(body: str) -> str:
    if not body:
        return 'none'
    has_directive = bool(re.search(r'OwnerDirectiveService|verifyAction|assertActionCurrent|assertFundedIssuance', body))
    has_policy = bool(re.search(r'OwnerActionPolicy|assertSolo|permitsSolo', body))
    if has_directive and has_policy:
        return 'directive+policy'
    if has_directive:
        return 'directive'
    if has_policy:
        return 'policy'
    return 'none'


def area_of(uri: str) -> str:
    u = uri.lstrip('/')
    if u.startswith(FROZEN_PREFIXES):
        return 'merchant(FROZEN)'
    if u.startswith('admin'):
        return 'admin'
    if u.startswith('api/v1'):
        return 'api'
    if u.startswith('agent'):
        return 'agent'
    if u.startswith('muwathaq') or u.startswith('internal'):
        return 'muwathaq'
    return 'public'


def permissions(middleware):
    out = []
    for mw in middleware:
        if mw.startswith('App\\Http\\Middleware\\PlatformPermissionMiddleware:'):
            out.extend(p for p in mw.split(':', 1)[1].split(',') if p)
        elif mw.endswith('OwnerMiddleware'):
            out.append('owner')
    return sorted(set(out))


def main():
    src = sys.argv[1] if len(sys.argv) > 1 else '/tmp/opencode/amial-routes.json'
    routes = json.load(open(src, encoding='utf-8'))
    cache = {}

    rows = []
    for r in routes:
        methods = [m for m in r['method'].split('|') if m]
        if not any(m in MUTATING for m in methods):
            continue
        cls, meth = controller_method(r['action'] or '')
        path = controller_file(cls) if cls else None
        if path is not None and path not in cache:
            cache[path] = None
        body = method_body(path, meth) if (path and meth) else ''
        keys = action_keys(body)
        via = service_markers(body)
        area = area_of(r['uri'])
        rows.append({
            'method': '|'.join(methods),
            'uri': r['uri'],
            'name': r['name'] or '',
            'controller': (r['action'] or 'Closure'),
            'area': area,
            'permissions': ' '.join(permissions(r['middleware'])),
            'governance': wiring(body),
            'via_services': via,
            'action_keys': ' '.join(keys),
            'status': ('FROZEN' if area.startswith('merchant')
                       else ('WIRED' if wiring(body) != 'none'
                             else ('INDIRECT' if via else 'UNWIRED'))),
        })

    OUT_DIR.mkdir(parents=True, exist_ok=True)
    csv_path = OUT_DIR / 'ACTION_INVENTORY.csv'
    with csv_path.open('w', newline='', encoding='utf-8') as fh:
        w = csv.DictWriter(fh, fieldnames=list(rows[0].keys()))
        w.writeheader()
        w.writerows(rows)

    by_area = Counter(r['area'] for r in rows)
    wired_by_area = defaultdict(Counter)
    for r in rows:
        wired_by_area[r['area']][r['status']] += 1
    admin = [r for r in rows if r['area'] == 'admin']
    perms_missing = [r for r in rows if r['area'] == 'admin' and not r['permissions']]

    md = ['# جرد إجراءات المنصّة — مولَّد من الكود', '',
          f'**المصدر:** `route:list` على رأس الفرع + مسح أجساد الدوال في `app/`.',
          f'**إجمالي المسارات المغيّرة للحالة:** {len(rows)}.', '',
          '## حسب المجال', '', '| المجال | الكل | مباشر | عبر خدمة | غير موصول | مجمّد |',
          '|---|---|---|---|---|---|']
    for area, total in by_area.most_common():
        c = wired_by_area[area]
        md.append(f'| {area} | {total} | {c["WIRED"]} | {c["INDIRECT"]} | {c["UNWIRED"]} | {c["FROZEN"]} |')

    md += ['', '## مسارات الإدارة غير الموصولة بسجلّ الحوكمة', '',
           'هذه إجراءاتٌ موجودةٌ وتعمل، لكنها لا تمرّ بـ`OwnerDirectiveService` ولا تُصنَّف في',
           '`OwnerActionPolicy` — فالمالك لا يملك عليها إثباتًا مرتبطًا بالطلب، والمراجعة لا تعرف',
           'أنها حوكمة. العدد:', f'**{sum(1 for r in admin if r["status"] == "UNWIRED")}** من {len(admin)}.', '',
           '| method | uri | controller | الصلاحيات |', '|---|---|---|---|']
    for r in sorted(admin, key=lambda x: x['uri']):
        if r['status'] == 'UNWIRED':
            md.append(f"| {r['method']} | `{r['uri']}` | `{r['controller']}` | {r['permissions'] or '—'} |")

    if perms_missing:
        md += ['', '## إجراءات إدارية بلا صلاحية `platform:` ظاهرة', '']
        md += [f"- `{r['method']} {r['uri']}` — `{r['controller']}`" for r in perms_missing]

    (OUT_DIR / 'ACTION_INVENTORY.md').write_text('\n'.join(md) + '\n', encoding='utf-8')

    print(f"CSV: {csv_path}")
    print(f"MD:  {OUT_DIR / 'ACTION_INVENTORY.md'}")
    print('حسب المجال:', dict(by_area))
    print('إدارة مباشر/عبر خدمة/غير موصول:',
          wired_by_area['admin']['WIRED'], '/', wired_by_area['admin']['INDIRECT'],
          '/', wired_by_area['admin']['UNWIRED'])


if __name__ == '__main__':
    main()
