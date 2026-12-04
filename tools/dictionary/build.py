"""Build Word JSONL from fixed vocabulary profiles and Kaikki snapshots."""

from __future__ import annotations

import argparse
from collections import Counter, defaultdict
from dataclasses import dataclass
import csv
import gzip
from io import BytesIO
import json
from pathlib import Path
import re
import unicodedata
from urllib.parse import quote, urlsplit
from zipfile import ZipFile

from openpyxl import load_workbook
from wordfreq import iter_wordlist

from freedict import read_freedict


LEVELS = ('A1', 'A2', 'B1', 'B2', 'C1', 'C2')
POS = {
    'noun': 'noun', 'verb': 'verb', 'adjective': 'adj', 'adverb': 'adv',
    'pronoun': 'pron', 'preposition': 'prep', 'determiner': 'det',
    'article': 'det', 'conjunction': 'conj', 'number': 'num',
    'modal auxiliary': 'verb', 'be-verb': 'verb', 'do-verb': 'verb',
    'have-verb': 'verb', 'interjection': 'intj', 'infinitive-to': 'particle',
}
DISPLAY_POS = {
    'adj': 'adjective', 'adv': 'adverb', 'pron': 'pronoun', 'prep': 'preposition',
    'det': 'determiner', 'conj': 'conjunction', 'num': 'number', 'intj': 'interjection',
}
ORTHOGRAPHY = str.maketrans({'’': "'", '‐': '-', '‑': '-'})
HEADWORD = re.compile(r"[A-Za-z]+(?:[-'][A-Za-z]+)*")
RUSSIAN = re.compile(r'[а-яё]+(?:[ -][а-яё]+){0,5}', re.IGNORECASE)
RUSSIAN_NOTE = re.compile(r'^(?:см\.|сокр\.|устар\.|неупотр\.|вариант\b|форма\b|сокращение\b)', re.I)
RUSSIAN_USAGE = re.compile(r'^(?:(?:австрал|амер|биол|бот|брит|воен|геогр|геол|жарг|зоол|книжн|'
                           r'комп|лингв|мат|мед|морск|перен|полит|разг|сленг|физ|хим|юр)\.\s+)+', re.I)
IPA = re.compile(r'/[^/\[\],;]+/|\[[^/\[\],;]+\]')
OLD = {'archaic', 'dated', 'obsolete', 'rare', 'nonstandard', 'misspelling'}
STANDARD = {'General-American', 'Received-Pronunciation', 'UK', 'US', 'Великобритания', 'США'}
REGIONS = {
    'en-GB': {'UK', 'British', 'England', 'Received-Pronunciation', 'London', 'Scotland',
              'Wales', 'Northern-Ireland', 'Великобритания'},
    'en-US': {'US', 'General-American', 'California', 'США'},
}
STOP = {'a', 'an', 'and', 'as', 'be', 'by', 'in', 'of', 'on', 'or', 'the', 'to', 'with'}
FREEDICT_URL = 'https://download.freedict.org/dictionaries/eng-rus/2026.11.26/freedict-eng-rus-2026.11.26.src.tar.xz'
IPA_DICT_URL = 'https://github.com/open-dict-data/ipa-dict/blob/972cd67dd5f96bc5660e28070cde26e3928abcd7/data/en_US.txt'


@dataclass(frozen=True)
class Profile:
    spelling: str
    pos: str
    level: str
    source: str


@dataclass
class Translation:
    words: list
    sense: str
    sense_id: str | None
    index: int
    edition: str


@dataclass
class Card:
    rating: tuple
    profile: Profile
    entry: dict
    translation: Translation
    ipa: str
    ipa_source: str
    readings: list


def load_profiles(cefrj, octanove):
    profiles = defaultdict(list)
    summary = {}
    with ZipFile(cefrj) as archive:
        workbook = load_workbook(BytesIO(archive.read('CEFR-J Wordlist Ver1.6.xlsx')),
                                 read_only=True, data_only=True)
    with octanove.open(encoding='utf-8-sig', newline='') as stream:
        oct_rows = [(r['headword'], r['pos'], r['CEFR']) for r in csv.DictReader(stream)]
    cefr_rows = [r[:3] for r in workbook['ALL_sep'].values][1:]
    workbook.close()

    for source, rows in (('CEFR-J 1.6', cefr_rows), ('Octanove 1.0', oct_rows)):
        counts = Counter()
        own_headwords = set()
        for spelling, part, level in rows:
            counts['rows'] += 1
            spelling = (spelling or '').strip().translate(ORTHOGRAPHY)
            if not HEADWORD.fullmatch(spelling):
                counts['not_single_headword'] += 1
                continue
            # The Octanove CSV has this typo in the verb remonstrate.
            part = 'verb' if (spelling, part) == ('remonstrate', 'vern') else part
            if part not in POS or level not in LEVELS:
                counts['missing_or_unknown_pos_or_level'] += 1
                continue
            profile = Profile(spelling, POS[part], level, source)
            headword = spelling.casefold()
            own_headwords.add(headword)
            if profile not in profiles[headword]:
                profiles[headword].append(profile)
                counts['accepted_rows'] += 1
            else:
                counts['duplicate_rows'] += 1
        summary[source] = dict(counts, unique_headwords=len(own_headwords))
    return profiles, summary


def load_kaikki(path, profiles):
    entries = defaultdict(list)
    # Match the source's literal field as a cheap prefilter. The parsed entry
    # still has to match its own language, word and POS.
    field = re.compile(rb'"word"\s*:\s*"([^"\\]+)"')
    target_words = {word.encode() for word in profiles}
    with gzip.open(path, 'rb') as stream:
        for line in stream:
            if not any(match[1].lower() in target_words or b'\xe2\x80' in match[1]
                       for match in field.finditer(line)):
                continue
            entry = json.loads(line)
            if entry.get('lang_code') != 'en':
                continue
            spelling = entry['word'].translate(ORTHOGRAPHY)
            headword = spelling.casefold()
            if headword in profiles:
                entries[headword].append(entry)
    return entries


def for_profile(entries, profile):
    return [entry for entry in entries if POS.get(entry['pos'], entry['pos']) == profile.pos
            and entry['word'].translate(ORTHOGRAPHY) == profile.spelling]


def modern_senses(entry):
    return [(index, sense) for index, sense in enumerate(entry.get('senses', []))
            if sense.get('glosses') and not sense.get('alt_of') and not sense.get('form_of')
            and not OLD.intersection(sense.get('tags', []))]


def lexical_russian(text):
    text = unicodedata.normalize('NFC', text.replace('\u0301', '').replace('\u0300', ''))
    text = text.translate(ORTHOGRAPHY).strip()
    if RUSSIAN_NOTE.match(text):
        return None
    text = RUSSIAN_USAGE.sub('', text)
    text = re.sub(r'\([^()]*\)', '', text).strip(' .')
    text = ' '.join(text.split())
    return text if RUSSIAN.fullmatch(text) else None


def russian_words(texts):
    return list(dict.fromkeys(word for text in texts if (word := lexical_russian(text))))


def translation_groups(items):
    groups = defaultdict(list)
    for item in items:
        if (item.get('code', item.get('lang_code')) == 'ru' and item.get('word')
                and not OLD.intersection(item.get('tags', []))):
            label = item.get('sense') or ''
            if not re.match(r'^\(?(archaic|obsolete|dated|rare|misspelling)\b', label, re.I):
                groups[label].append(item['word'])
    for label, texts in groups.items():
        if words := russian_words(texts):
            yield label, words


def tokens(text):
    return set(re.findall(r'[a-z]+', text.lower())) - STOP


def table_index(label, senses):
    if len(senses) == 1:
        return senses[0][0]
    query = tokens(label.split(' — ', 1)[0])
    if query:
        for index, sense in senses:
            gloss = tokens(' '.join(sense['glosses']))
            if len(query & gloss) / len(query) >= 0.6:
                return index
    # An explicit English translation-table label is itself a source sense.
    return len(senses) + 10


def translations(entry, edition):
    senses = modern_senses(entry)
    for index, sense in senses:
        gloss = sense['glosses'][-1]
        if edition == 'ru':
            if not RUSSIAN_NOTE.match(gloss) and (words := russian_words(re.split(r'[,;]', gloss))):
                yield Translation(words, gloss, sense.get('id'), index, edition)
        else:
            if re.match(r'^\(?(archaic|obsolete|dated|rare|misspelling)\b', gloss, re.I):
                continue
            for label, words in translation_groups(sense.get('translations', [])):
                yield Translation(words, label or gloss, sense.get('id'), index, edition)

    if edition == 'en' and senses:
        for label, words in translation_groups(entry.get('translations', [])):
            if label or len(senses) == 1:
                index = table_index(label, senses)
                sense = dict(senses).get(index, {})
                yield Translation(words, label or sense['glosses'][-1], sense.get('id'), index, 'en-table')


def regional(sound):
    tags = set(sound.get('tags', []) + sound.get('raw_tags', []))
    return {locale for locale, labels in REGIONS.items() if tags & labels}


def entry_sounds(entry):
    return [sound for sound in entry.get('sounds', [])
            if not OLD.intersection(sound.get('tags', [])) and 'plural' not in sound.get('tags', [])]


def transcriptions(entry):
    sounds = []
    for sound in entry_sounds(entry):
        value = sound.get('ipa', '').strip()
        if value.startswith('[[') and value.endswith(']]'):
            value = value[1:-1]
        match = re.match(r'^(/[^/]+/|\[[^\[\]]+\])', value)
        if not match:
            continue
        value = match[1]
        parts = re.split(r'[,;]', value[1:-1], maxsplit=1)
        ipa = value[0] + parts[0].strip() + value[-1]
        if IPA.fullmatch(ipa) and not ipa[1:-1].startswith('-') and not ipa[1:-1].endswith('-'):
            sounds.append({**sound, 'ipa': ipa})
    return sounds


def ipa_keys(entry):
    return {re.sub(r'[/\[\].ˈˌ\s\u032f]', '', sound['ipa']) for sound in transcriptions(entry)}


def compatible(entry, counterparts):
    keys = ipa_keys(entry)
    if keys:
        return [other for other in counterparts if keys & ipa_keys(other)]
    # A cross-edition reading may be borrowed only when the matching spelling
    # and POS give one modern pronunciation group in the other edition.
    spoken = [other for other in counterparts if ipa_keys(other)]
    if spoken and all(ipa_keys(other) & ipa_keys(spoken[0]) for other in spoken):
        return spoken
    return []


def choose_ipa(entries):
    for entry in entries:
        if sounds := transcriptions(entry):
            preferred = min(sounds, key=ipa_priority)
            return preferred['ipa'], entry
    return None, None


def ipa_priority(sound):
    tags = set(sound.get('tags', []) + sound.get('raw_tags', []))
    regional_only = tags and not (tags & STANDARD)
    is_rp = 'Received-Pronunciation' in tags
    return (not sound['ipa'].startswith('/'), bool(regional_only), not is_rp)


def audio_options(entries):
    options = defaultdict(dict)
    for entry in entries:
        for sound in entry_sounds(entry):
            filename = sound.get('audio')
            if not filename or len(filename) > 250 or '|' in filename:
                continue
            country = re.match(r'^en-(uk|gb|us|au|ca|nz|ie|za)-', filename, re.I)
            locales = regional(sound)
            if country:
                locale = {'uk': 'en-GB', 'gb': 'en-GB', 'us': 'en-US'}.get(country[1].lower())
            elif len(locales) == 1:
                locale = next(iter(locales))
            else:
                locale = None
            urls = (sound.get('mp3_url'), sound.get('ogg_url'))
            url = next((value for value in urls if value and urlsplit(value).scheme == 'https'
                        and urlsplit(value).hostname == 'upload.wikimedia.org'), None)
            if locale and url:
                title = 'File:' + filename.replace('_', ' ')
                options[locale].setdefault(title, url)
    # A single recording with contradictory tags cannot stand for two dialects.
    conflicting = options['en-GB'].keys() & options['en-US'].keys()
    return {locale: {title: url for title, url in links.items() if title not in conflicting}
            for locale, links in options.items()}


def wiki_entry(edition, word):
    anchor = 'English' if edition == 'en' else quote('Английский')
    return f'https://{edition}.wiktionary.org/wiki/{quote(word, safe="")}#{anchor}'


def single_ipa(ipa_dict, profile, english, russian):
    if len(english) <= 1 and len(russian) <= 1:
        return ipa_dict.get(profile.spelling)
    return None


def select_card(word_profiles, english, russian, ipa_dict):
    coverage = set()
    choices = []
    ipa_fallback = []
    for profile in word_profiles:
        en = for_profile(english, profile)
        ru = for_profile(russian, profile)
        if en or ru:
            coverage.add('same_pos')
        if any(ipa_keys(entry) for entry in en + ru):
            coverage.add('ipa')

        for edition, entries, counterparts in (('en', en, ru), ('ru', ru, en)):
            for entry in entries:
                others = compatible(entry, counterparts)
                readings = [entry, *others] if edition == 'en' else [*others, entry]
                ipa, spoken_entry = choose_ipa(readings)
                for translation in translations(entry, edition):
                    coverage.add('russian')
                    # Preserve the source's sense order. A RU first sense can
                    # outrank a secondary EN sense, as with blue and bake.
                    rating = (LEVELS.index(profile.level), translation.index,
                              ('en', 'ru', 'en-table').index(translation.edition))
                    if not ipa:
                        fallback = single_ipa(ipa_dict, profile, [item for item in en if modern_senses(item)],
                                              [item for item in ru if modern_senses(item)])
                        if fallback:
                            ipa_fallback.append(Card(rating, profile, entry, translation, fallback,
                                                     IPA_DICT_URL, [entry]))
                        continue
                    coverage.add('russian_and_ipa')
                    if edition == 'en' and spoken_entry is entry:
                        coverage.add('english_edition_complete')
                    ipa_edition = edition if spoken_entry is entry else ('ru' if edition == 'en' else 'en')
                    ipa_source = wiki_entry(ipa_edition, spoken_entry['word'])
                    choices.append(Card(rating, profile, entry, translation, ipa, ipa_source, readings))
    return coverage, min(choices or ipa_fallback, key=lambda card: card.rating, default=None)


def freedict_card(word_profiles, english, russian, freedict, ipa_dict):
    choices = []
    for profile in word_profiles:
        en = [entry for entry in for_profile(english, profile) if modern_senses(entry)]
        ru = [entry for entry in for_profile(russian, profile) if modern_senses(entry)]
        for entry in for_profile(freedict, profile):
            for translation in translations(entry, 'freedict'):
                # If this POS has English homographs, use the FreeDict gloss
                # only when it selects exactly one modern Wiktionary entry.
                matches = [item for item in en if table_index(translation.sense, modern_senses(item))
                           in dict(modern_senses(item))] if len(en) > 1 else en
                spoken = matches[0] if len(matches) == 1 else None
                if spoken:
                    readings = [spoken, *compatible(spoken, ru)]
                elif not en and len(ru) == 1:
                    readings = ru
                else:
                    readings = []
                ipa, ipa_entry = choose_ipa(readings)
                if ipa:
                    ipa_source = wiki_entry('en' if ipa_entry is spoken else 'ru', ipa_entry['word'])
                else:
                    ipa = single_ipa(ipa_dict, profile, en, ru)
                    ipa_source = IPA_DICT_URL
                if ipa:
                    gloss_order = table_index(translation.sense, modern_senses(spoken)) if spoken else 0
                    rating = (LEVELS.index(profile.level), gloss_order, translation.index)
                    choices.append(Card(rating, profile, entry, translation, ipa, ipa_source, readings))
    return min(choices, key=lambda card: card.rating, default=None)


def load_ipa_dict(path, *, include_variants=False):
    items = {}
    with path.open(encoding='utf-8') as stream:
        for line in stream:
            word, ipa = line.strip().split('\t', 1)
            if include_variants or IPA.fullmatch(ipa):
                items[word] = ipa
    return items


def credited_audio(options, metadata):
    audio = {}
    for locale, links in options.items():
        for title, url in links.items():
            if record := metadata.get(title):
                audio[locale] = {'url': url, **record}
                break
    return audio or None


def load_commons(path):
    reader = gzip.open if path.suffix == '.gz' else open
    with reader(path, 'rt', encoding='utf-8') as stream:
        return json.load(stream)


def read_reviewed(path, profiles, ranks, english, pronunciations, rejected, metadata):
    cards = []
    candidates = []
    seen = set()
    with path.open(encoding='utf-8', newline='') as stream:
        for row in csv.DictReader(stream, delimiter='\t'):
            spelling = row['english']
            headword = spelling.casefold()
            profile = next((p for p in profiles.get(headword, [])
                            if (p.spelling, p.pos, p.level) == (spelling, row['pos'], row['level'])), None)
            if headword in seen or headword not in rejected or headword not in ranks or profile is None:
                raise ValueError(f'{spelling}: expected a unique rejected headword with a matching level, POS and rank')
            seen.add(headword)
            entry = next((e for e in english.get(headword, [])
                          if e['word'] == row['sense_headword']
                          and (e['pos'] == profile.pos or e['pos'] == 'name' and profile.pos == 'noun')
                          and any(sense.get('id') == row['sense_id'] for sense in e.get('senses', []))), None)
            if entry is None:
                raise ValueError(f'{spelling}: reviewed Kaikki sense is missing')
            english_source = wiki_entry('en', entry['word'])
            if row['ipa_source'] == 'ipa-dict':
                ipa_lookup = pronunciations.get(headword, '').split(', ')
                ipa_source = IPA_DICT_URL
            elif row['ipa_source'] == 'kaikki-en':
                ipa_lookup = [sound['ipa'] for sound in transcriptions(entry)]
                ipa_source = english_source
            else:
                raise ValueError(f'{spelling}: unknown IPA source')
            if row['ipa'] not in ipa_lookup or not IPA.fullmatch(row['ipa']):
                raise ValueError(f'{spelling}: reviewed IPA is missing from its source')
            if (not row['sense'] or not lexical_russian(row['russian'])
                    or not row['translation_origin'] or not row['translation_entry']
                    or urlsplit(row['translation_url']).scheme != 'https'):
                raise ValueError(f'{spelling}: incomplete reviewed translation')
            options = audio_options([entry])
            candidates.append({'english': headword, 'audio': options})
            cards.append({
                'english': spelling,
                'russian': row['russian'],
                'ipa': row['ipa'],
                'level': profile.level,
                'frequency_rank': ranks[headword],
                'part_of_speech': DISPLAY_POS.get(profile.pos, profile.pos),
                'topic': None,
                'alternate_answers': None,
                'audio': credited_audio(options, metadata),
                '_source': {
                    'level': profile.source,
                    'frequency': 'wordfreq 3.1.1 en best',
                    'translation': row['translation_url'],
                    'translation_origin': row['translation_origin'],
                    'translation_entry': row['translation_entry'],
                    'ipa': ipa_source,
                    'english_sense': english_source,
                    'sense_id': row['sense_id'],
                    'sense': row['sense'],
                    'etymology': entry.get('etymology_number'),
                    'reviewed': True,
                },
            })
    return sorted(cards, key=lambda row: row['frequency_rank']), candidates


def audio_coverage(rows, key):
    gb = sum(bool((row.get(key) or {}).get('en-GB')) for row in rows)
    us = sum(bool((row.get(key) or {}).get('en-US')) for row in rows)
    both = sum(all((row.get(key) or {}).get(locale) for locale in REGIONS) for row in rows)
    return {'en-GB': gb, 'en-US': us, 'both': both, 'either': gb + us - both}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for arg in ('cefrj', 'octanove', 'kaikki-en', 'kaikki-ru', 'out'):
        parser.add_argument(f'--{arg}', type=Path, required=True)
    parser.add_argument('--freedict', type=Path, help='English–Russian FreeDict TEI source archive')
    parser.add_argument('--ipa-dict', type=Path, help='IPA Dict en_US.txt')
    parser.add_argument('--commons', type=Path, help='Pinned Commons file metadata JSON')
    parser.add_argument('--reviewed', type=Path, help='TSV of reviewed translations for excluded headwords')
    parser.add_argument('--reviewed-commons', type=Path, help='Pinned Commons metadata for the reviewed headwords')
    args = parser.parse_args()
    starter_path = Path(__file__).resolve().parents[2] / 'database/seeders/data/starter-words.json'
    starter = json.loads(starter_path.read_text(encoding='utf-8'))
    starter_headwords = {row['english'].casefold() for row in starter}
    profiles, profile_summary = load_profiles(args.cefrj, args.octanove)
    english = load_kaikki(args.kaikki_en, profiles)
    russian = load_kaikki(args.kaikki_ru, profiles)
    freedict = read_freedict(args.freedict, profiles) if args.freedict else {}
    ipa_dict = load_ipa_dict(args.ipa_dict) if args.ipa_dict else {}
    ranks = {word: rank for rank, word in enumerate(iter_wordlist('en', 'best'), 1)
             if word in profiles}
    commons = load_commons(args.commons) if args.commons else None
    output = []
    candidates = []
    coverage_counts = Counter()
    excluded = defaultdict(list)
    supplements = defaultdict(list)
    for word, word_profiles in sorted(profiles.items()):
        en, ru = english.get(word, []), russian.get(word, [])
        coverage, card = select_card(word_profiles, en, ru, ipa_dict)
        coverage_counts.update(coverage)
        if word in ranks:
            coverage_counts['frequency_rank'] += 1
        if 'russian_and_ipa' in coverage and word in ranks:
            coverage_counts['complete_profile_words'] += 1
            if 'english_edition_complete' in coverage:
                coverage_counts['english_edition_complete_with_rank'] += 1
        if word in starter_headwords:
            continue
        free = freedict.get(word, [])
        if card is None and word in ranks and free:
            card = freedict_card(word_profiles, en, ru, free, ipa_dict)
        if card is None or word not in ranks:
            if not (en or ru or free):
                reason = 'no_exact_lemma'
            elif 'same_pos' not in coverage:
                reason = 'no_same_spelling_and_pos'
            elif 'russian' not in coverage:
                reason = 'no_eligible_russian_sense'
            elif card is None:
                reason = 'no_compatible_ipa'
            else:
                reason = 'no_frequency_rank'
            excluded[reason].append(word)
            continue

        profile, translation = card.profile, card.translation
        raw_audio = audio_options(card.readings)
        if card.ipa_source == IPA_DICT_URL:
            supplements['ipa_dict'].append(word)
        if translation.edition == 'freedict':
            supplements['freedict'].append(word)
        edition = translation.edition.split('-')[0]
        translation_source = FREEDICT_URL if edition == 'freedict' else wiki_entry(edition, card.entry['word'])
        output.append({
            'english': profile.spelling,
            'russian': translation.words[0],
            'ipa': card.ipa,
            'level': profile.level,
            'frequency_rank': ranks[word],
            'part_of_speech': DISPLAY_POS.get(profile.pos, profile.pos),
            'topic': None,
            'alternate_answers': {'ru': translation.words[1:]} if len(translation.words) > 1 else None,
            'audio': credited_audio(raw_audio, commons or {}),
            '_source': {
                'level': profile.source,
                'translation': translation_source,
                'ipa': card.ipa_source,
                'sense': translation.sense,
                'sense_id': translation.sense_id,
                'etymology': card.entry.get('etymology_number'),
            },
        })
        candidates.append({'english': word, 'audio': raw_audio})

    words = starter + output
    reviewed = []
    reviewed_candidates = []
    if args.reviewed:
        rejected = set(excluded['no_eligible_russian_sense'])
        reviewed_metadata = load_commons(args.reviewed_commons) if args.reviewed_commons else {}
        pronunciations = load_ipa_dict(args.ipa_dict, include_variants=True) if args.ipa_dict else {}
        reviewed, reviewed_candidates = read_reviewed(args.reviewed, profiles, ranks, english, pronunciations,
                                                      rejected, (commons or {}) | reviewed_metadata)
        recovered = {row['english'].casefold() for row in reviewed}
        excluded['no_eligible_russian_sense'] = [word for word in excluded['no_eligible_russian_sense']
                                                if word not in recovered]
        words += reviewed
    args.out.mkdir(parents=True, exist_ok=True)
    with (args.out / 'words.jsonl').open('w', encoding='utf-8', newline='\n') as stream:
        for row in words:
            stream.write(json.dumps(row, ensure_ascii=False, separators=(',', ':')) + '\n')
    titles = sorted({title for row in candidates for links in row['audio'].values() for title in links})
    (args.out / 'commons-titles.json').write_text(json.dumps(titles, ensure_ascii=False) + '\n', encoding='utf-8')
    final_audio = [{**row, 'audio': row['audio'] or {}} for row in words]
    report = {
        'profiles': profile_summary,
        'profile_headwords': len(profiles),
        'profile_coverage': dict(sorted(coverage_counts.items())),
        'excluded': {reason: {'count': len(items), 'headwords': items}
                     for reason, items in sorted(excluded.items())},
        'preserved_starter_headwords': len(starter),
        'preserved_starter_in_profiles': len(profiles.keys() & starter_headwords),
        'generated_headwords': len(output),
        'total_headwords': len(words),
        'levels': dict(sorted(Counter(row['level'] for row in words).items())),
        'translation_editions': dict(Counter(urlsplit(row['_source']['translation']).hostname for row in output)),
        'supplements': {source: {'count': len(items), 'headwords': items}
                        for source, items in sorted(supplements.items())},
        'kaikki_regional_links': audio_coverage(candidates, 'audio'),
        'commons_files_requested': len(titles),
        'commons_files_with_reusable_metadata': sum(bool(commons[title]) for title in titles) if commons else None,
        'audio_with_attribution_including_starter': audio_coverage(final_audio, 'audio'),
    }
    if args.reviewed:
        reviewed_titles = sorted({title for row in reviewed_candidates for links in row['audio'].values()
                                  for title in links})
        (args.out / 'commons-reviewed-titles.json').write_text(
            json.dumps(reviewed_titles, ensure_ascii=False) + '\n', encoding='utf-8')
        report['reviewed'] = {
            'base_headwords': len(starter) + len(output),
            'added_headwords': len(reviewed),
            'translation_origins': dict(sorted(Counter(
                row['_source']['translation_origin'] for row in reviewed).items())),
            'levels': dict(sorted(Counter(row['level'] for row in reviewed).items())),
            'kaikki_regional_links': audio_coverage(reviewed_candidates, 'audio'),
            'commons_files_requested': len(reviewed_titles),
            'commons_files_with_reusable_metadata': sum(
                bool((commons or {}).get(title) or reviewed_metadata.get(title)) for title in reviewed_titles),
            'credited_audio': audio_coverage(reviewed, 'audio'),
        }
    (args.out / 'report.json').write_text(json.dumps(report, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
    concise = {**report}
    for category in ('excluded', 'supplements'):
        concise[category] = {key: value['count'] for key, value in report[category].items()}
    print(json.dumps(concise, ensure_ascii=False, indent=2))


if __name__ == '__main__':
    main()
