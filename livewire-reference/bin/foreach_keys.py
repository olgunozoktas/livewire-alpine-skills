"""The foreach-missing-key check of review.py: each loop body, whatever its length.

The old rule was one pattern that read at most 220 characters after the @foreach
line, so a loop with a longer body was never checked (measured on a real
component library: 193 loops had no wire:key while the regex rule reported 0).

This check pairs each @foreach and @forelse with its own @endforeach and
@endforelse (a stack, so nested loops pair correctly), stops a @forelse body at
its bare @empty, and reports the loop when the FIRST opening HTML tag of its body
(outside nested loops) has no wire:key. A wire:key deeper in the body does not
count: Livewire keys the element that the loop repeats.
"""
import re

ERROR = "ERROR"
RULE = "foreach-missing-key"
MESSAGE = "A @foreach with no wire:key on the first element of its body."
FIX = ("Add wire:key to the first element inside the loop. Without it you get "
       '"Component already initialized" and "Snapshot missing".')

# @foreach / @forelse / their ends / @empty. A leading @@ is an escaped directive.
DIRECTIVE = re.compile(r"(?<!@)@(foreach|forelse|endforeach|endforelse|empty)\b")
TAG_OPEN = re.compile(r"<([a-zA-Z][\w.:-]*|\{\{)")  # a tag name, or a dynamic Blade echo: <{{ $tag }} ...>
KEY_ATTR = re.compile(r"(?<![\w-])(?:wire:key|:wire:key|:key|key)\s*=")


def blank(text: str, pattern: str) -> str:
    """Replace each match with spaces, keeping its line ends, so offsets stay true."""
    return re.sub(pattern, lambda m: re.sub(r"[^\n]", " ", m.group(0)), text, flags=re.S)


def paren_end(text: str, i: int) -> int:
    """Return the offset after the balanced (...) that starts at or after i, or -1."""
    j = i
    while j < len(text) and text[j] in " \t":
        j += 1
    if j >= len(text) or text[j] != "(":
        return -1
    depth, quote = 0, ""
    while j < len(text):
        c = text[j]
        if quote:
            if c == "\\":
                j += 1
            elif c == quote:
                quote = ""
        elif c in "'\"":
            quote = c
        elif c == "(":
            depth += 1
        elif c == ")":
            depth -= 1
            if depth == 0:
                return j + 1
        j += 1
    return -1


def tag_attrs(text: str, i: int) -> str:
    """Return the text of the tag that starts at i, up to its '>' outside quotes and {{ }}."""
    j, quote, echo = i + 1, "", 0
    while j < len(text):
        if echo:
            if text.startswith("}}", j):
                echo -= 1
                j += 2
                continue
        elif quote:
            if text[j] == quote:
                quote = ""
        elif text.startswith("{{", j):
            echo += 1
            j += 2
            continue
        elif text[j] in "'\"":
            quote = text[j]
        elif text[j] == ">":
            return text[i:j]
        j += 1
    return text[i:]


def loops(text: str):
    """Return (start, body_start, body_end, children) for each loop, nesting-aware."""
    found, stack = [], []
    for m in DIRECTIVE.finditer(text):
        word = m.group(1)
        if word in ("foreach", "forelse"):
            end = paren_end(text, m.end())
            if end == -1:
                continue                     # not a directive call: skip it
            stack.append({"kind": word, "start": m.start(), "body": end,
                          "stop": None, "children": []})
        elif word == "empty":
            if paren_end(text, m.end()) != -1:
                continue                     # @empty($x) is a block of its own
            if stack and stack[-1]["kind"] == "forelse" and stack[-1]["stop"] is None:
                stack[-1]["stop"] = m.start()
        else:
            want = "foreach" if word == "endforeach" else "forelse"
            if not stack or stack[-1]["kind"] != want:
                continue                     # an unpaired end: the template is broken
            loop = stack.pop()
            if loop["stop"] is None:
                loop["stop"] = m.start()
            found.append(loop)
            if stack:
                stack[-1]["children"].append(loop)
    return found


def first_tag(text: str, loop):
    """Return the offset of the first opening tag of the body outside nested loops, or -1."""
    pos = loop["body"]
    for child in sorted(loop["children"], key=lambda c: c["start"]):
        if child["start"] >= loop["stop"]:
            break                            # in the @empty part of a @forelse
        m = TAG_OPEN.search(text, pos, child["start"])
        if m:
            return m.start()
        pos = max(pos, child_end(text, child))
    m = TAG_OPEN.search(text, pos, loop["stop"])
    return m.start() if m else -1


def child_end(text: str, child) -> int:
    """Return the offset after a nested loop's end directive."""
    m = re.compile(r"@end(?:foreach|forelse)\b").search(text, child["stop"])
    return m.end() if m else child["stop"]


def check_foreach_keys(src: str, path: str = "<input>"):
    """Report each loop whose first body element has no wire:key."""
    text = blank(src, r"\{\{--.*?--\}\}")
    text = blank(text, r"<!--.*?-->")
    out = []
    for loop in loops(text):
        at = first_tag(text, loop)
        if at == -1:
            continue                         # no element to key: text only
        if KEY_ATTR.search(tag_attrs(text, at)):
            continue
        line = text.count("\n", 0, loop["start"]) + 1
        out.append({
            "rule": RULE, "severity": ERROR, "file": path, "line": line,
            "message": MESSAGE, "fix": FIX,
            "snippet": src[loop["start"]:].split("\n")[0].strip()[:90],
        })
    return out


def self_test_cases():
    """(label, source, expected finding lines) for review.py's self-test."""
    long_body = "\n".join(f"        <span>{{{{ $p->field{i} }}}}</span>" for i in range(30))
    return [
        ("short, no key", '@foreach ($posts as $p)\n    <div>{{ $p->title }}</div>\n@endforeach', [1]),
        ("short, key", '@foreach ($posts as $p)\n    <div wire:key="{{ $p->id }}">{{ $p->title }}</div>\n@endforeach', []),
        ("body over 1,000 chars, no key",
         "<ul>\n@foreach ($posts as $p)\n    <li>\n" + long_body + "\n    </li>\n@endforeach\n</ul>", [2]),
        ("body over 1,000 chars, key",
         "@foreach ($posts as $p)\n    <li wire:key=\"p-{{ $p->id }}\">\n" + long_body + "\n    </li>\n@endforeach", []),
        ("key only deeper in the body",
         '@foreach ($a as $b)\n<div>\n<span wire:key="{{ $b }}"></span>\n</div>\n@endforeach', [1]),
        ("key after an attribute with ->",
         '@foreach ($a as $b)\n<div class="{{ $b->c }}" wire:key="{{ $b->id }}"></div>\n@endforeach', []),
        ("nested: inner has no key",
         '@foreach ($a as $b)\n<div wire:key="{{ $b->id }}">\n@foreach ($b->items as $i)\n<p>{{ $i }}</p>\n@endforeach\n</div>\n@endforeach', [3]),
        ("nested: outer starts with the inner loop",
         '@foreach ($a as $b)\n@foreach ($b->items as $i)\n<p wire:key="{{ $i }}"></p>\n@endforeach\n@endforeach', []),
        ("forelse, no key; @empty part ignored",
         '@forelse ($a as $b)\n<li>{{ $b }}</li>\n@empty\n<li>none</li>\n@endforelse', [1]),
        ("forelse, key; @empty part has no key",
         '@forelse ($a as $b)\n<li wire:key="{{ $b }}">{{ $b }}</li>\n@empty\n<li>none</li>\n@endforelse', []),
        ("forelse, text body; a tag only in @empty",
         '@forelse ($a as $b)\n{{ $b }},\n@empty\n<p>none</p>\n@endforelse', []),
        ("comment hides no key",
         '@foreach ($a as $b)\n{{-- <div wire:key="x"> --}}\n<div></div>\n@endforeach', [1]),
        ("livewire tag with :key",
         '@foreach ($a as $b)\n<livewire:row :key="$b->id" :row="$b" />\n@endforeach', []),
        ("parens in the loop expression",
         '@foreach ($a->filter(fn ($x) => $x->ok()) as $b)\n<div></div>\n@endforeach', [1]),
        ("dynamic tag name with key",
         "@foreach ($a as $src)\n<{{ $src['url'] !== null ? 'a' : 'span' }} wire:key=\"source-{{ $loop->index }}\"><span>{{ $src['label'] }}</span></{{ $t }}>\n@endforeach", []),
        ("dynamic tag name, no key",
         "@foreach ($a as $src)\n<{{ $t }} class=\"x\"></{{ $t }}>\n@endforeach", [1]),
        ("text only body", '@foreach ($a as $b)\n{{ $b }},\n@endforeach', []),
    ]
