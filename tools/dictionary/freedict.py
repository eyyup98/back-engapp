"""Read the English–Russian FreeDict source archive by entry and sense."""

from collections import defaultdict
from tarfile import open as open_tar
from xml.etree import ElementTree as ET


TEI = '{http://www.tei-c.org/ns/1.0}'
POS = {
    'n': 'noun', 'pn': 'name', 'v': 'verb', 'adj': 'adj', 'adv': 'adv',
    'article': 'article', 'determiner': 'det', 'conjunction': 'conj',
    'interjection': 'intj', 'numeral': 'num', 'particle': 'particle',
    'postposition': 'postp', 'preposition': 'prep', 'pronoun': 'pron',
}


def read_freedict(path, headwords):
    entries = defaultdict(list)
    with open_tar(path, 'r:xz') as archive, archive.extractfile('eng-rus/eng-rus.tei') as stream:
        for _, element in ET.iterparse(stream, events=('end',)):
            if element.tag != f'{TEI}entry':
                continue
            word = element.findtext(f'{TEI}form/{TEI}orth', '')
            pos = POS.get(element.findtext(f'{TEI}gramGrp/{TEI}pos'))
            if pos and word.casefold() in headwords:
                senses = []
                for sense in element.findall(f'{TEI}sense'):
                    glosses = [d.text for d in sense.iter(f'{TEI}def') if d.text]
                    if len(glosses) != 1:
                        continue
                    quotes = sense.findall(f'{TEI}cit[@type="trans"]/{TEI}quote')
                    translations = [{'code': 'ru', 'word': t.text} for t in quotes if t.text]
                    if translations:
                        senses.append({'glosses': glosses, 'translations': translations})
                entries[word.casefold()].append({'word': word, 'pos': pos, 'senses': senses})
            element.clear()
    return entries
