#!/usr/bin/env python3
"""
Fake News Verification Helper & Fallback Engine.
Reads a JSON payload from stdin and writes a JSON result to stdout.

Modes:
  - "prepare": validates scope, normalizes input type, extracts URL/podcast metadata,
               and gathers live internet search context + fact-check links.
  - "full":    runs "prepare" and also computes the Python-based accuracy score,
               logical explanation, and credible source list (used when Gemini API
               key is absent or unavailable).
"""

from __future__ import annotations

import html
import ipaddress
import json
import math
import re
import socket
import sys
import urllib.error
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET
from html.parser import HTMLParser
from typing import Any

OUT_OF_SCOPE_MESSAGE = (
    "This feature is not available here. "
    "Please enter a news claim, article, or link to verify."
)

USER_AGENT = (
    "Mozilla/5.0 (Windows NT 10.0; Win64; x64) "
    "AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36"
)

STOPWORDS = {
    "a", "an", "and", "are", "as", "at", "be", "been", "being", "but", "by",
    "can", "could", "did", "do", "does", "for", "from", "had", "has", "have",
    "he", "her", "here", "him", "his", "how", "i", "if", "in", "into", "is",
    "it", "its", "just", "may", "might", "more", "most", "no", "not", "of",
    "on", "or", "other", "our", "out", "over", "said", "says", "she", "should",
    "so", "some", "such", "than", "that", "the", "their", "them", "then",
    "there", "these", "they", "this", "those", "through", "to", "too", "under",
    "up", "very", "was", "we", "were", "what", "when", "where", "which",
    "while", "who", "will", "with", "would", "you", "your", "true", "false",
    "claim", "claims", "article", "news", "report", "reports", "reportedly",
}

REPUTABLE_DOMAINS = {
    "reuters.com", "apnews.com", "bbc.com", "bbc.co.uk", "npr.org",
    "pbs.org", "nytimes.com", "washingtonpost.com", "wsj.com", "theguardian.com",
    "economist.com", "nature.com", "science.org", "who.int", "cdc.gov",
    "nasa.gov", "nih.gov", "europa.eu", "un.org", "snopes.com",
    "politifact.com", "factcheck.org", "fullfact.org", "afp.com",
    "bloomberg.com", "ft.com", "abcnews.go.com", "cbsnews.com", "nbcnews.com",
    "cnn.com", "aljazeera.com", "dw.com", "en.wikipedia.org",
}

SATIRE_OR_LOW_TRUST_DOMAINS = {
    "theonion.com", "babylonbee.com", "clickhole.com", "worldnewsdailyreport.com",
    "nationalreport.net", "empirenews.net", "waterfordwhispersnews.com",
    "weeklyworldnews.com", "beforeitsnews.com", "naturalnews.com",
}

DEBUNK_KEYWORDS = {
    "false", "fake", "hoax", "debunk", "debunked", "debunking", "misleading",
    "fabricated", "satire", "unfounded", "baseless", "incorrect", "not true",
    "no evidence", "pants on fire", "altered", "manipulated", "scam",
    "conspiracy", "myth", "myths", "misinformation", "disinformation",
    "rumor", "rumour", "false claim",
}

CONFIRM_KEYWORDS = {
    "confirmed", "announced", "official", "published", "study finds", "data shows",
    "according to", "approved", "passed", "signed", "verified", "true",
}


class PageTextExtractor(HTMLParser):
    """Lightweight stdlib HTML parser extracting title, meta tags, JSON-LD, and body text."""

    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.in_title = False
        self.skip_depth = 0
        self.in_ld_json = False
        self.title_parts: list[str] = []
        self.text_parts: list[str] = []
        self.ld_json_parts: list[str] = []
        self.meta: dict[str, str] = {}

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        t = tag.lower()
        attr_map = {k.lower(): (v or "") for k, v in attrs}

        if t == "title":
            self.in_title = True
        elif t == "script":
            script_type = attr_map.get("type", "").lower()
            if "ld+json" in script_type:
                self.in_ld_json = True
            else:
                self.skip_depth += 1
        elif t in {"style", "noscript", "svg", "nav", "footer", "header"}:
            self.skip_depth += 1
        elif t == "meta":
            key = (attr_map.get("property") or attr_map.get("name") or "").lower().strip()
            content = attr_map.get("content", "").strip()
            if key and content and key not in self.meta:
                self.meta[key] = content

    def handle_endtag(self, tag: str) -> None:
        t = tag.lower()
        if t == "title":
            self.in_title = False
        elif t == "script":
            if self.in_ld_json:
                self.in_ld_json = False
            elif self.skip_depth > 0:
                self.skip_depth -= 1
        elif t in {"style", "noscript", "svg", "nav", "footer", "header"}:
            if self.skip_depth > 0:
                self.skip_depth -= 1

    def handle_data(self, data: str) -> None:
        if self.in_title:
            self.title_parts.append(data)
        elif self.in_ld_json:
            self.ld_json_parts.append(data)
        elif self.skip_depth == 0:
            cleaned = re.sub(r"\s+", " ", data).strip()
            if len(cleaned) >= 3:
                self.text_parts.append(cleaned)


def is_url(text: str) -> bool:
    stripped = text.strip()
    return bool(re.match(r"^https?://[^\s/$.?#].[^\s]*$", stripped, re.IGNORECASE))


def detect_input_type(raw_text: str, requested_type: str) -> str:
    req = (requested_type or "auto").strip().lower()
    if req in {"claim", "article", "url", "podcast"}:
        return req

    stripped = raw_text.strip()
    lower = stripped.lower()

    if is_url(stripped):
        podcast_hosts = (
            "open.spotify.com/episode",
            "open.spotify.com/show",
            "podcasts.apple.com",
            "podcasts.google.com",
            "podbean.com",
            "anchor.fm",
            "buzzsprout.com",
            "transistor.fm",
            "simplecast.com",
            "overcast.fm",
        )
        if any(h in lower for h in podcast_hosts) or lower.endswith(".rss"):
            return "podcast"
        return "url"

    if re.search(r"(\[\d{1,2}:\d{2}\]|\bhost\s*:|\bguest\s*:|\bpodcast\b|\bepisode\s+\d+)", lower):
        return "podcast"

    word_count = len(stripped.split())
    if word_count >= 55 or "\n\n" in stripped:
        return "article"

    return "claim"


def check_scope(raw_text: str, input_type: str) -> tuple[bool, str]:
    """
    Strictly reject trivial, casual, or unrelated queries (greetings, date, weather,
    general chat, math/coding prompts). Allow news claims, articles, URLs, podcasts,
    and factual statements.
    """
    text = raw_text.strip()
    if not text:
        return False, OUT_OF_SCOPE_MESSAGE

    if is_url(text):
        return True, ""

    normalized = re.sub(r"[^\w\s'?]", " ", text.lower())
    normalized = re.sub(r"\s+", " ", normalized).strip()
    words = normalized.split()

    # Exact or prefix greetings and small talk
    greetings = {
        "hi", "hello", "hey", "hiya", "yo", "sup", "good morning",
        "good afternoon", "good evening", "good night", "how are you",
        "how are u", "whats up", "what's up", "how is it going",
        "how's it going", "thanks", "thank you", "thx", "bye", "goodbye",
        "see you", "ok", "okay", "cool", "nice", "test", "testing",
        "who are you", "what are you", "what is your name", "whats your name",
        "what's your name", "help", "help me",
    }
    if normalized.rstrip("?") in greetings:
        return False, OUT_OF_SCOPE_MESSAGE

    if len(words) <= 6 and any(
        normalized.startswith(g + " ") for g in ("hi", "hello", "hey", "thanks", "thank you")
    ):
        return False, OUT_OF_SCOPE_MESSAGE

    # Date, time, weather, casual personal queries
    out_of_scope_patterns = [
        r"\b(what|whats|what's|tell me)\s+(is\s+)?(the\s+)?(current\s+|todays\s+|today's\s+)?(date|day|time)\b",
        r"\bwhat\s+day\s+is\s+(it|today)\b",
        r"\b(today'?s\s+date|current\s+time|time\s+now)\b",
        r"\b(what|how|whats|what's|tell me)\s+(is\s+)?(the\s+)?weather\b",
        r"\bweather\s+(today|tomorrow|forecast|in\s+\w+)\b",
        r"\b(is it going to rain|will it rain today|temperature today)\b",
        r"\b(tell me a joke|make me laugh|write a poem|write a story|sing a song)\b",
        r"\b(write|create|generate)\s+(a\s+)?(python|php|javascript|java|html|css|sql)\s+(code|script|program|function)\b",
        r"\b(how are you doing|are you a robot|are you ai|do you have feelings)\b",
        r"\b(what should i eat|recommend a movie|good morning everyone)\b",
        r"^(calculate|solve|compute)\s+[\d\s+\-*/().=?]+$",
        r"^[\d\s+\-*/().=?]+$",
    ]
    for pat in out_of_scope_patterns:
        if re.search(pat, normalized):
            return False, OUT_OF_SCOPE_MESSAGE

    # Single-word non-claim inputs
    if len(words) < 3 and input_type == "claim":
        return False, OUT_OF_SCOPE_MESSAGE

    return True, ""


def is_safe_public_url(url: str) -> tuple[bool, str]:
    """Prevent SSRF by allowing only public http/https URLs."""
    try:
        parsed = urllib.parse.urlparse(url)
    except Exception:
        return False, "Invalid URL format."

    if parsed.scheme.lower() not in {"http", "https"} or not parsed.hostname:
        return False, "Only valid HTTP/HTTPS URLs are supported."

    host = parsed.hostname.lower()
    if host in {"localhost", "127.0.0.1", "::1", "0.0.0.0"} or host.endswith(".local"):
        return False, "Local or private network URLs cannot be verified."

    try:
        infos = socket.getaddrinfo(host, None)
        for info in infos:
            ip_str = info[4][0]
            ip_obj = ipaddress.ip_address(ip_str.split("%")[0])
            if (
                ip_obj.is_private
                or ip_obj.is_loopback
                or ip_obj.is_link_local
                or ip_obj.is_reserved
                or ip_obj.is_multicast
            ):
                return False, "Private or internal IP addresses cannot be accessed."
    except socket.gaierror:
        # Let fetch step report DNS failure cleanly if unreachable
        pass
    except Exception:
        return False, "Unable to validate target host."

    return True, ""


def fetch_url_content(url: str) -> dict[str, Any]:
    """Fetch web page or podcast/RSS link and extract structured text."""
    safe, err = is_safe_public_url(url)
    if not safe:
        return {"ok": False, "error": err, "url": url}

    parsed = urllib.parse.urlparse(url)
    domain = (parsed.hostname or "").lower().lstrip("www.")

    # Special handling for YouTube links via oEmbed (lightweight & reliable)
    if domain in {"youtube.com", "m.youtube.com", "youtu.be"}:
        oembed_url = (
            "https://www.youtube.com/oembed?format=json&url="
            + urllib.parse.quote(url, safe="")
        )
        try:
            req = urllib.request.Request(oembed_url, headers={"User-Agent": USER_AGENT})
            with urllib.request.urlopen(req, timeout=8) as resp:
                data = json.loads(resp.read().decode("utf-8", errors="replace"))
            title = data.get("title", "")
            author = data.get("author_name", "")
            return {
                "ok": True,
                "url": url,
                "domain": domain,
                "title": title,
                "site_name": f"YouTube ({author})" if author else "YouTube",
                "description": f"YouTube video/podcast by {author}: {title}",
                "excerpt": f"Title: {title}. Channel/Creator: {author}.",
            }
        except Exception:
            pass

    req = urllib.request.Request(
        url,
        headers={
            "User-Agent": USER_AGENT,
            "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
            "Accept-Language": "en-US,en;q=0.9",
        },
    )
    try:
        with urllib.request.urlopen(req, timeout=10) as resp:
            content_type = resp.headers.get("Content-Type", "").lower()
            raw_bytes = resp.read(350_000)
            charset = resp.headers.get_content_charset() or "utf-8"
            body = raw_bytes.decode(charset, errors="replace")
    except urllib.error.HTTPError as e:
        return {
            "ok": False,
            "url": url,
            "domain": domain,
            "error": f"HTTP {e.code} while fetching URL.",
        }
    except Exception as e:
        return {
            "ok": False,
            "url": url,
            "domain": domain,
            "error": f"Could not fetch URL content ({type(e).__name__}).",
        }

    # RSS / XML podcast feed handling
    if "xml" in content_type or body.lstrip().startswith("<?xml"):
        try:
            root = ET.fromstring(body)
            channel_title = root.findtext(".//channel/title") or ""
            item_title = root.findtext(".//channel/item/title") or ""
            item_desc = root.findtext(".//channel/item/description") or ""
            clean_desc = re.sub(r"<[^>]+>", " ", html.unescape(item_desc))
            clean_desc = re.sub(r"\s+", " ", clean_desc).strip()[:1200]
            return {
                "ok": True,
                "url": url,
                "domain": domain,
                "title": item_title or channel_title,
                "site_name": channel_title or domain,
                "description": clean_desc,
                "excerpt": f"{channel_title} — {item_title}. {clean_desc}".strip(),
            }
        except Exception:
            pass

    parser = PageTextExtractor()
    try:
        parser.feed(body)
        parser.close()
    except Exception:
        pass

    title = (
        parser.meta.get("og:title")
        or parser.meta.get("twitter:title")
        or " ".join(parser.title_parts)
    )
    title = re.sub(r"\s+", " ", title).strip()

    description = (
        parser.meta.get("og:description")
        or parser.meta.get("description")
        or parser.meta.get("twitter:description")
        or ""
    )
    description = re.sub(r"\s+", " ", description).strip()

    site_name = parser.meta.get("og:site_name") or domain
    body_text = " ".join(parser.text_parts)
    body_text = re.sub(r"\s+", " ", body_text).strip()[:2200]

    # Pull headline/description from JSON-LD if available
    for block in parser.ld_json_parts[:3]:
        try:
            ld = json.loads(block)
            items = ld if isinstance(ld, list) else [ld]
            for item in items:
                if isinstance(item, dict):
                    if not title and isinstance(item.get("headline"), str):
                        title = item["headline"].strip()
                    if not description and isinstance(item.get("description"), str):
                        description = item["description"].strip()
        except Exception:
            continue

    excerpt_parts = [p for p in [title, description, body_text] if p]
    excerpt = " — ".join(excerpt_parts)[:2500]

    return {
        "ok": True,
        "url": url,
        "domain": domain,
        "title": title,
        "site_name": site_name,
        "description": description,
        "excerpt": excerpt,
    }


def extract_search_query(text: str, max_terms: int = 10) -> str:
    """Build a concise search query from claim/article/title text."""
    cleaned = re.sub(r"https?://\S+", " ", text)
    cleaned = re.sub(r"[^\w\s'-]", " ", cleaned)
    tokens = cleaned.split()

    prioritized: list[str] = []
    regular: list[str] = []
    seen: set[str] = set()

    for tok in tokens:
        low = tok.lower().strip("'-")
        if len(low) <= 2 or low in STOPWORDS or low in seen:
            continue
        seen.add(low)
        if tok[0].isupper() or any(ch.isdigit() for ch in tok):
            prioritized.append(tok)
        else:
            regular.append(tok)

    combined = (prioritized + regular)[:max_terms]
    if not combined:
        combined = [t for t in tokens if len(t) > 1][:max_terms]
    return " ".join(combined)


def query_google_news_rss(query: str, limit: int = 6) -> list[dict[str, str]]:
    """Fetch live news search results via Google News RSS."""
    if not query.strip():
        return []
    url = (
        "https://news.google.com/rss/search?q="
        + urllib.parse.quote(query)
        + "&hl=en-US&gl=US&ceid=US:en"
    )
    results: list[dict[str, str]] = []
    try:
        req = urllib.request.Request(url, headers={"User-Agent": USER_AGENT})
        with urllib.request.urlopen(req, timeout=8) as resp:
            xml_data = resp.read().decode("utf-8", errors="replace")
        root = ET.fromstring(xml_data)
        for item in root.findall(".//channel/item")[:limit]:
            title = (item.findtext("title") or "").strip()
            link = (item.findtext("link") or "").strip()
            pub_date = (item.findtext("pubDate") or "").strip()
            source_el = item.find("source")
            publisher = (source_el.text or "").strip() if source_el is not None else ""
            if title and link:
                results.append(
                    {
                        "title": title,
                        "url": link,
                        "publisher": publisher or "Google News",
                        "published": pub_date,
                    }
                )
    except Exception:
        pass
    return results


def query_wikipedia(query: str, limit: int = 3) -> list[dict[str, str]]:
    """Fetch background factual context from Wikipedia search API."""
    if not query.strip():
        return []
    url = (
        "https://en.wikipedia.org/w/api.php?action=query&list=search&utf8=1"
        "&format=json&srlimit="
        + str(limit)
        + "&srsearch="
        + urllib.parse.quote(query)
    )
    results: list[dict[str, str]] = []
    try:
        req = urllib.request.Request(
            url,
            headers={"User-Agent": "FakeNewsVerifier/1.0 (local-xampp-app)"},
        )
        with urllib.request.urlopen(req, timeout=8) as resp:
            data = json.loads(resp.read().decode("utf-8", errors="replace"))
        for entry in data.get("query", {}).get("search", []):
            title = entry.get("title", "").strip()
            snippet = re.sub(r"<[^>]+>", "", html.unescape(entry.get("snippet", ""))).strip()
            if title:
                wiki_url = "https://en.wikipedia.org/wiki/" + urllib.parse.quote(
                    title.replace(" ", "_")
                )
                results.append(
                    {
                        "title": title,
                        "snippet": snippet,
                        "url": wiki_url,
                        "publisher": "Wikipedia",
                    }
                )
    except Exception:
        pass
    return results


def build_fact_check_suggestions(query: str) -> list[dict[str, str]]:
    """Build direct search links across respected independent fact-checking outlets."""
    q_encoded = urllib.parse.quote(query[:140])
    return [
        {
            "name": "Google Fact Check Explorer",
            "url": f"https://toolbox.google.com/factcheck/explorer/search/{q_encoded}",
            "note": "Search ClaimReview ratings from IFCN-certified fact-checkers.",
        },
        {
            "name": "Reuters Fact Check",
            "url": f"https://www.reuters.com/site-search/?query={q_encoded}+fact+check",
            "note": "Cross-check against Reuters global verification reports.",
        },
        {
            "name": "AP Fact Check",
            "url": f"https://apnews.com/search?q={q_encoded}",
            "note": "Check Associated Press reporting and debunks.",
        },
        {
            "name": "Snopes",
            "url": f"https://www.snopes.com/?s={q_encoded}",
            "note": "Check viral claims, rumors, and urban legends.",
        },
        {
            "name": "PolitiFact",
            "url": f"https://www.politifact.com/search/?q={q_encoded}",
            "note": "Verify political and public policy statements.",
        },
    ]


def domain_matches(domain: str, known_set: set[str]) -> bool:
    d = domain.lower().lstrip("www.")
    return any(d == k or d.endswith("." + k) for k in known_set)


def run_python_verification(
    raw_text: str,
    input_type: str,
    url_info: dict[str, Any] | None,
    news_hits: list[dict[str, str]],
    wiki_hits: list[dict[str, str]],
    search_query: str,
) -> dict[str, Any]:
    """
    Evaluate claim/article/URL/podcast using live news/Wikipedia evidence,
    source credibility signals, and basic logical consistency checks.
    """
    analysis_text = raw_text
    if url_info and url_info.get("ok") and url_info.get("excerpt"):
        analysis_text = url_info["excerpt"]

    lower_text = analysis_text.lower()
    logic_checks: list[str] = []
    score = 50.0  # Neutral baseline when evidence is initially unknown

    # 1. Domain credibility check (if URL provided)
    if url_info:
        domain = url_info.get("domain", "")
        if not url_info.get("ok"):
            score -= 10
            logic_checks.append(
                f"URL fetch issue: {url_info.get('error', 'Target page could not be retrieved.')}"
            )
        elif domain_matches(domain, SATIRE_OR_LOW_TRUST_DOMAINS):
            score -= 38
            logic_checks.append(
                f"Source domain ({domain}) is a known satire or low-reliability publisher."
            )
        elif domain_matches(domain, REPUTABLE_DOMAINS):
            score += 22
            logic_checks.append(
                f"Source domain ({domain}) belongs to an established news, academic, or official institution."
            )
        else:
            logic_checks.append(
                f"Source domain ({domain}) is not on the curated primary wire/institutional list; cross-checking content."
            )

    # 2. Linguistic & logical red-flag checks
    sensational_patterns = [
        r"\b100%\s*(proven|guaranteed|cures?|effective|fake)\b",
        r"\bmiracle\s+cures?\b",
        r"\bthey\s+(do\s+not|don'?t)\s+want\s+you\s+to\s+know\b",
        r"\bshare\s+before\s+(it\s+gets\s+|it'?s\s+)?deleted\b",
        r"\bbreaking\s*:\s*shocking\b",
        r"\bsecretly\s+(admitted|banned|implanted|hiding)\b",
        r"\b(mainstream\s+media|big\s+pharma)\s+(won'?t|will\s+not|refuses?\s+to)\s+tell\s+you\b",
    ]
    sensational_hits = sum(1 for pat in sensational_patterns if re.search(pat, lower_text))
    if sensational_hits > 0:
        penalty = min(32, sensational_hits * 16)
        score -= penalty
        logic_checks.append(
            "Sensational or manipulative phrasing detected (e.g., absolute guarantees or conspiracy framing), which is common in misleading claims."
        )

    all_caps_words = re.findall(r"\b[A-Z]{4,}\b", analysis_text)
    if len(all_caps_words) >= 4:
        score -= 8
        logic_checks.append(
            "Heavy use of all-caps emphasis suggests clickbait framing rather than neutral reporting."
        )

    # Check if the text itself cites verifiable numbers, dates, or named institutions
    has_attribution = bool(
        re.search(
            r"\b(according to|reported by|study published|university|ministry|department|reuters|associated press|who|cdc|nasa)\b",
            lower_text,
        )
    )
    if has_attribution:
        score += 6
        logic_checks.append(
            "The text references specific institutions, studies, or named sources that can be checked."
        )
    elif input_type == "article" and len(analysis_text.split()) >= 40:
        score -= 6
        logic_checks.append(
            "The article excerpt lacks explicit attribution to named primary sources or institutions."
        )

    # 3. Cross-reference against live Google News RSS & Wikipedia hits
    query_terms = {
        t.lower()
        for t in search_query.split()
        if len(t) > 2 and t.lower() not in STOPWORDS
    }

    debunk_hits = 0
    confirm_hits = 0
    reputable_news_matches = 0
    best_overlap = 0.0

    for item in news_hits:
        title_low = item.get("title", "").lower()
        pub_low = item.get("publisher", "").lower()
        title_words = set(re.findall(r"[a-z0-9]+", title_low))
        overlap = (
            len(query_terms & title_words) / max(1, min(len(query_terms), 6))
            if query_terms
            else 0.0
        )
        best_overlap = max(best_overlap, overlap)

        if overlap >= 0.25 and any(k in title_low for k in DEBUNK_KEYWORDS):
            debunk_hits += 1
        elif overlap >= 0.34 and (
            any(k in title_low for k in CONFIRM_KEYWORDS)
            or any(
                r.split(".")[0] in pub_low
                for r in ("reuters", "associated press", "bbc", "npr", "ap news", "cnn", "guardian", "nytimes")
            )
        ):
            confirm_hits += 1
            reputable_news_matches += 1

    if debunk_hits > 0:
        score -= min(38, debunk_hits * 18)
        logic_checks.append(
            f"Live news search found {debunk_hits} report(s) flagging or debunking closely related claims as false or misleading."
        )
    elif reputable_news_matches > 0:
        score += min(28, 12 + reputable_news_matches * 7)
        logic_checks.append(
            f"Live news search matched {reputable_news_matches} recent report(s) from established outlets covering the same topic."
        )
    elif best_overlap >= 0.4 and len(news_hits) >= 2:
        score += 10
        logic_checks.append(
            "Related coverage was found in live news results, though major fact-check or wire confirmation is limited."
        )
    elif wiki_hits and best_overlap < 0.34:
        # Check Wikipedia overlap for timeless/historical factual statements
        wiki_overlap = 0.0
        for w in wiki_hits:
            w_text = (w.get("title", "") + " " + w.get("snippet", "")).lower()
            w_words = set(re.findall(r"[a-z0-9]+", w_text))
            if query_terms:
                wiki_overlap = max(
                    wiki_overlap,
                    len(query_terms & w_words) / max(1, min(len(query_terms), 6)),
                )
        if wiki_overlap >= 0.5:
            score += 12
            logic_checks.append(
                "Key entities and background context align with reference entries on Wikipedia."
            )
        else:
            score -= 6
            logic_checks.append(
                "Little corroborating news coverage matched the exact claim in live search results; treat as unverified without primary proof."
            )
    else:
        score -= 8
        logic_checks.append(
            "No strong corroborating coverage appeared in live news search results for these specific terms."
        )

    final_score = int(max(5, min(95, round(score))))

    if final_score >= 78:
        verdict = "Likely Accurate"
    elif final_score >= 60:
        verdict = "Mostly Accurate / Supported"
    elif final_score >= 42:
        verdict = "Mixed / Needs Context"
    elif final_score >= 25:
        verdict = "Likely Misleading"
    else:
        verdict = "Likely False"

    # Build concise explanation
    evidence_summary_parts: list[str] = []
    if url_info and url_info.get("ok") and url_info.get("title"):
        evidence_summary_parts.append(
            f"Analyzed content from '{url_info['title']}' ({url_info.get('domain', '')})."
        )
    if debunk_hits > 0:
        evidence_summary_parts.append(
            "Live search results include fact-checking or reporting that disputes or debunks key aspects of this claim."
        )
    elif reputable_news_matches > 0:
        evidence_summary_parts.append(
            "Multiple established news sources returned by live search corroborate the core subject of this claim."
        )
    elif news_hits or wiki_hits:
        evidence_summary_parts.append(
            "Live search returned partial background context, but direct independent confirmation of every detail remains limited."
        )
    else:
        evidence_summary_parts.append(
            "Live search did not return clear independent confirmation for this specific statement, so caution is warranted."
        )

    if sensational_hits > 0:
        evidence_summary_parts.append(
            "The wording also uses exaggerated or emotionally charged phrasing typical of unreliable posts."
        )

    credible_sources: list[dict[str, str]] = []
    seen_urls: set[str] = set()
    for item in news_hits[:4]:
        u = item.get("url", "")
        if u and u not in seen_urls:
            seen_urls.add(u)
            credible_sources.append(
                {
                    "title": item["title"],
                    "url": u,
                    "publisher": item.get("publisher", "News Source"),
                }
            )
    for w in wiki_hits[:2]:
        u = w.get("url", "")
        if u and u not in seen_urls:
            seen_urls.add(u)
            credible_sources.append(
                {
                    "title": f"{w['title']} — Wikipedia",
                    "url": u,
                    "publisher": "Wikipedia",
                }
            )

    return {
        "in_scope": True,
        "accuracy_percent": final_score,
        "verdict": verdict,
        "explanation": " ".join(evidence_summary_parts),
        "logic_checks": logic_checks[:4],
        "fact_check_suggestions": build_fact_check_suggestions(search_query or analysis_text[:100]),
        "credible_sources": credible_sources,
        "engine": "Python Live Search & Logic Verifier",
    }


def main() -> int:
    try:
        raw_stdin = sys.stdin.read()
        payload = json.loads(raw_stdin) if raw_stdin.strip() else {}
    except Exception as exc:
        print(json.dumps({"ok": False, "error": f"Invalid JSON input: {exc}"}))
        return 1

    raw_input = str(payload.get("input", "")).strip()
    requested_type = str(payload.get("input_type", "auto")).strip().lower()
    mode = str(payload.get("mode", "full")).strip().lower()

    detected_type = detect_input_type(raw_input, requested_type)
    in_scope, refusal_msg = check_scope(raw_input, detected_type)

    if not in_scope:
        print(
            json.dumps(
                {
                    "ok": True,
                    "in_scope": False,
                    "message": refusal_msg,
                    "input_type": detected_type,
                },
                ensure_ascii=False,
            )
        )
        return 0

    url_info: dict[str, Any] | None = None
    content_for_query = raw_input
    if is_url(raw_input):
        url_info = fetch_url_content(raw_input)
        if url_info.get("ok"):
            content_for_query = url_info.get("title") or url_info.get("excerpt") or raw_input

    search_query = extract_search_query(content_for_query)
    news_hits = query_google_news_rss(search_query, limit=6)
    wiki_hits = query_wikipedia(search_query, limit=3)

    if mode == "prepare":
        print(
            json.dumps(
                {
                    "ok": True,
                    "in_scope": True,
                    "input_type": detected_type,
                    "url_info": url_info,
                    "search_query": search_query,
                    "news_hits": news_hits,
                    "wiki_hits": wiki_hits,
                    "fact_check_suggestions": build_fact_check_suggestions(
                        search_query or raw_input[:100]
                    ),
                },
                ensure_ascii=False,
            )
        )
        return 0

    result = run_python_verification(
        raw_text=raw_input,
        input_type=detected_type,
        url_info=url_info,
        news_hits=news_hits,
        wiki_hits=wiki_hits,
        search_query=search_query,
    )
    result["ok"] = True
    result["input_type"] = detected_type
    result["extracted_title"] = (url_info or {}).get("title", "")
    print(json.dumps(result, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
