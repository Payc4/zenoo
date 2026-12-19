#!/usr/bin/env python3
"""
Builds the quiz's extra breed lists from the *.tsv files in this folder:

  public/quiz/breeds.{en,lt,uk,pl}.js   window.ZQ_MORE_BREEDS for the quiz (app.js merges it
                                        with the hand-written breeds in content.<locale>.js)
  tools/breeds/breed-photos.csv          every breed with the photo file name it should have

Each TSV row: id, English, Lithuanian, Ukrainian, Polish, adult kg min, kg max, energy 1-5,
country key, purpose key, search aliases (comma separated).

The fact shown on the breed slide is built from the country and the purpose, so it says
nothing that isn't in the data. The FCI groups the breeds come from: fci.be/en/nomenclature.

Run:  python3 tools/breeds/build.py
"""
import csv, glob, json, os, re

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, '..', '..'))
LANGS = ['en', 'lt', 'uk', 'pl']

# The 26 hand-written breeds in content.<locale>.js: English name + aliases for searching, and
# they stay first when the list is shown without a search.
EXISTING = {
    'labrador': ('Labrador Retriever', 'lab,labrador'), 'golden': ('Golden Retriever', 'golden'),
    'gsd': ('German Shepherd', 'gsd,alsatian,shepherd,aviganis'), 'frenchie': ('French Bulldog', 'frenchie,bulldog'),
    'dachshund': ('Dachshund', 'teckel,sausage,taksas,jamnik,такса'), 'poodle-toy': ('Poodle (toy)', 'poodle,pudelis,pudel'),
    'poodle-mini': ('Poodle (miniature)', 'poodle,pudelis,pudel'), 'poodle-std': ('Poodle (standard)', 'poodle,pudelis,pudel'),
    'bichon': ('Bichon Frisé', 'bichon'), 'yorkie': ('Yorkshire Terrier', 'yorkie'),
    'pomeranian': ('Pomeranian', 'pom,spitz,spicas,szpic,шпіц'), 'pug': ('Pug', 'mops,mopsas'),
    'maltese': ('Maltese', 'maltese'), 'shihtzu': ('Shih Tzu', 'shih tzu'), 'chihuahua': ('Chihuahua', 'chi'),
    'cavalier': ('Cavalier King Charles Spaniel', 'cavalier,ckcs'), 'jackrussell': ('Jack Russell Terrier', 'jack russell,jrt'),
    'beagle': ('Beagle', 'beagle'), 'cocker': ('English Cocker Spaniel', 'cocker'),
    'bordercollie': ('Border Collie', 'collie'), 'aussie': ('Australian Shepherd', 'aussie'),
    'husky': ('Siberian Husky', 'husky,haskis'), 'samoyed': ('Samoyed', 'samoyed,samojedas'),
    'minischnauzer': ('Miniature Schnauzer', 'schnauzer,šnauceris'), 'havanese': ('Havanese', 'havanese'),
    'staffie': ('Staffordshire Bull Terrier', 'staffy,staffie,sbt'),
}

# Common breeds shown (after the hand-written ones) when nothing is typed; the rest appear when searching.
POPULAR = ['malinois', 'dobermann', 'boxer', 'rottweiler', 'cane-corso', 'great-dane', 'bulldog', 'amstaff',
           'bernese', 'malamute', 'akita', 'shiba', 'dalmatian', 'weimaraner', 'gsp', 'vizsla', 'springer',
           'westie', 'scottie', 'bull-terrier', 'boston-terrier', 'chow-chow', 'shar-pei', 'collie-rough', 'sheltie',
           'corgi-pembroke', 'cattle-dog', 'spitz-mini', 'keeshond', 'papillon', 'lhasa', 'whippet',
           'italian-greyhound', 'basset-hound', 'newfoundland', 'st-bernard', 'leonberger', 'caucasian',
           'central-asian', 'russian-toy', 'airedale', 'dachshund-mini', 'american-cocker', 'schnauzer',
           'giant-schnauzer', 'min-pinscher', 'irish-setter', 'flatcoat', 'cz-wolfdog', 'white-swiss', 'hovawart',
           'cairn', 'parson-russell', 'fox-wire', 'pekingese', 'chinese-crested', 'coton', 'tibetan-terrier',
           'east-siberian-laika', 'west-siberian-laika', 'greyhound', 'borzoi', 'rhodesian', 'bloodhound', 'pbgv']

COUNTRIES = {  # name as used in the sentence: en plain, lt/uk/pl genitive ("iš ...", "з ...", "z ...")
    'af': ('Afghanistan', 'Afganistano', 'Афганістану', 'Afganistanu'),
    'ar': ('Argentina', 'Argentinos', 'Аргентини', 'Argentyny'),
    'at': ('Austria', 'Austrijos', 'Австрії', 'Austrii'),
    'au': ('Australia', 'Australijos', 'Австралії', 'Australii'),
    'ba': ('Bosnia and Herzegovina', 'Bosnijos ir Hercegovinos', 'Боснії і Герцеговини', 'Bośni i Hercegowiny'),
    'bahr': ('Bosnia and Herzegovina and Croatia', 'Bosnijos ir Hercegovinos bei Kroatijos', 'Боснії і Герцеговини та Хорватії', 'Bośni i Hercegowiny oraz Chorwacji'),
    'be': ('Belgium', 'Belgijos', 'Бельгії', 'Belgii'),
    'befr': ('Belgium and France', 'Belgijos ir Prancūzijos', 'Бельгії та Франції', 'Belgii i Francji'),
    'br': ('Brazil', 'Brazilijos', 'Бразилії', 'Brazylii'),
    'ca': ('Canada', 'Kanados', 'Канади', 'Kanady'),
    'caf': ('Central Africa', 'Centrinės Afrikos', 'Центральної Африки', 'Afryki Środkowej'),
    'ch': ('Switzerland', 'Šveicarijos', 'Швейцарії', 'Szwajcarii'),
    'cn': ('China', 'Kinijos', 'Китаю', 'Chin'),
    'co': ('Colombia', 'Kolumbijos', 'Колумбії', 'Kolumbii'),
    'cs': ('Czechoslovakia', 'Čekoslovakijos', 'Чехословаччини', 'Czechosłowacji'),
    'cz': ('the Czech Republic', 'Čekijos', 'Чехії', 'Czech'),
    'de': ('Germany', 'Vokietijos', 'Німеччини', 'Niemiec'),
    'dech': ('Germany and Switzerland', 'Vokietijos ir Šveicarijos', 'Німеччини та Швейцарії', 'Niemiec i Szwajcarii'),
    'dk': ('Denmark', 'Danijos', 'Данії', 'Danii'),
    'dkse': ('Denmark and Sweden', 'Danijos ir Švedijos', 'Данії та Швеції', 'Danii i Szwecji'),
    'ee': ('Estonia', 'Estijos', 'Естонії', 'Estonii'),
    'es': ('Spain', 'Ispanijos', 'Іспанії', 'Hiszpanii'),
    'fi': ('Finland', 'Suomijos', 'Фінляндії', 'Finlandii'),
    'fr': ('France', 'Prancūzijos', 'Франції', 'Francji'),
    'gb': ('Great Britain', 'Didžiosios Britanijos', 'Великої Британії', 'Wielkiej Brytanii'),
    'gl': ('Greenland', 'Grenlandijos', 'Гренландії', 'Grenlandii'),
    'gr': ('Greece', 'Graikijos', 'Греції', 'Grecji'),
    'hr': ('Croatia', 'Kroatijos', 'Хорватії', 'Chorwacji'),
    'hu': ('Hungary', 'Vengrijos', 'Угорщини', 'Węgier'),
    'idn': ('Bali, Indonesia', 'Balio salos Indonezijoje', 'Балі в Індонезії', 'Bali w Indonezji'),
    'ie': ('Ireland', 'Airijos', 'Ірландії', 'Irlandii'),
    'il': ('Israel', 'Izraelio', 'Ізраїлю', 'Izraela'),
    'is': ('Iceland', 'Islandijos', 'Ісландії', 'Islandii'),
    'it': ('Italy', 'Italijos', 'Італії', 'Włoch'),
    'jp': ('Japan', 'Japonijos', 'Японії', 'Japonii'),
    'kr': ('Korea', 'Korėjos', 'Кореї', 'Korei'),
    'kz': ('Kazakhstan', 'Kazachstano', 'Казахстану', 'Kazachstanu'),
    'ma': ('Morocco', 'Maroko', 'Марокко', 'Maroka'),
    'me': ('Montenegro', 'Juodkalnijos', 'Чорногорії', 'Czarnogóry'),
    'meast': ('the Middle East', 'Artimųjų Rytų', 'Близького Сходу', 'Bliskiego Wschodu'),
    'mg': ('Madagascar', 'Madagaskaro', 'Мадагаскару', 'Madagaskaru'),
    'mk': ('North Macedonia', 'Šiaurės Makedonijos', 'Північної Македонії', 'Macedonii Północnej'),
    'mkrs': ('North Macedonia and Serbia', 'Šiaurės Makedonijos ir Serbijos', 'Північної Македонії та Сербії', 'Macedonii Północnej i Serbii'),
    'ml': ('Mali', 'Malio', 'Малі', 'Mali'),
    'mt': ('Malta', 'Maltos', 'Мальти', 'Malty'),
    'mx': ('Mexico', 'Meksikos', 'Мексики', 'Meksyku'),
    'nl': ('the Netherlands', 'Nyderlandų', 'Нідерландів', 'Holandii'),
    'no': ('Norway', 'Norvegijos', 'Норвегії', 'Norwegii'),
    'pe': ('Peru', 'Peru', 'Перу', 'Peru'),
    'pl': ('Poland', 'Lenkijos', 'Польщі', 'Polski'),
    'pt': ('Portugal', 'Portugalijos', 'Португалії', 'Portugalii'),
    'ro': ('Romania', 'Rumunijos', 'Румунії', 'Rumunii'),
    'rs': ('Serbia', 'Serbijos', 'Сербії', 'Serbii'),
    'ru': ('Russia', 'Rusijos', 'Росії', 'Rosji'),
    'se': ('Sweden', 'Švedijos', 'Швеції', 'Szwecji'),
    'si': ('Slovenia', 'Slovėnijos', 'Словенії', 'Słowenii'),
    'sk': ('Slovakia', 'Slovakijos', 'Словаччини', 'Słowacji'),
    'th': ('Thailand', 'Tailando', 'Таїланду', 'Tajlandii'),
    'tibet': ('Tibet', 'Tibeto', 'Тибету', 'Tybetu'),
    'tr': ('Turkey', 'Turkijos', 'Туреччини', 'Turcji'),
    'tw': ('Taiwan', 'Taivano', 'Тайваню', 'Tajwanu'),
    'us': ('the United States', 'JAV', 'США', 'Stanów Zjednoczonych'),
    'uy': ('Uruguay', 'Urugvajaus', 'Уругваю', 'Urugwaju'),
    'za': ('South Africa', 'Pietų Afrikos', 'Південної Африки', 'Afryki Południowej'),
}

PURPOSES = {  # completes: en "where it was bred …", lt "Ji buvo išvesta …", uk "Її вивели …", pl "Wyhodowano ją …"
    'herd': ('to herd sheep', 'avims ganyti', 'для випасання овець', 'do pasienia owiec'),
    'cattle': ('to drive and herd cattle', 'galvijams varyti ir ganyti', 'для випасання та переганяння худоби', 'do pędzenia i pilnowania bydła'),
    'flockguard': ('to guard flocks against wolves and bears', 'bandoms saugoti nuo vilkų ir lokių', 'для охорони отар від вовків і ведмедів', 'do ochrony stad przed wilkami i niedźwiedziami'),
    'guard': ('to guard homes and property', 'namams ir turtui saugoti', 'для охорони домівок і майна', 'do pilnowania domów i obejść'),
    'farm': ('as an all-round farm dog that also kept barns free of rats', 'įvairiems ūkio darbams, taip pat žiurkėms tvartuose gaudyti', 'як універсального фермерського собаку, який також ловив щурів', 'jako wszechstronnego psa gospodarskiego, który tępił też szczury'),
    'molosser': ('as a powerful guard dog', 'sargybai, kuriai reikėjo stiprių šunų', 'як потужного собаку-охоронця', 'jako silnego psa stróżującego'),
    'biggame': ('to hunt big game', 'stambiems žvėrims medžioti', 'для полювання на великого звіра', 'do polowań na grubą zwierzynę'),
    'swiss': ('to work on mountain farms, herding cattle and pulling carts', 'galvijams ganyti ir vežimėliams traukti kalnų ūkiuose', 'для роботи на гірських фермах: пасти худобу й тягати візки', 'do pracy w górskich gospodarstwach: pilnowania bydła i ciągnięcia wózków'),
    'waterrescue': ('to work with fishermen and rescue people from the water', 'žvejams padėti ir žmonėms iš vandens gelbėti', 'щоб допомагати рибалкам і рятувати людей на воді', 'do pomocy rybakom i ratowania ludzi z wody'),
    'mountainrescue': ('to find and rescue travellers in the mountains', 'keliautojų paieškai ir gelbėjimui kalnuose', 'щоб шукати й рятувати мандрівників у горах', 'do odnajdywania i ratowania wędrowców w górach'),
    'terrier': ('to hunt foxes and vermin', 'lapėms ir graužikams medžioti', 'для полювання на лисиць і гризунів', 'do polowań na lisy i gryzonie'),
    'ratter': ('to catch rats', 'žiurkėms gaudyti', 'для ловлі щурів', 'do łapania szczurów'),
    'sled': ('to pull sleds over long distances in the cold', 'rogėms traukti ilgus atstumus per šalčius', 'щоб тягати сани на великі відстані в холоді', 'do ciągnięcia sań na długich dystansach w mrozie'),
    'nordichunt': ('to hunt elk, bears and game birds in the northern forests', 'šiaurės miškuose briedžiams, lokiams ir paukščiams medžioti', 'для полювання на лосів, ведмедів і птахів у північних лісах', 'do polowań na łosie, niedźwiedzie i ptactwo w północnych lasach'),
    'reindeer': ('to herd reindeer and guard the farm', 'šiaurės elniams ganyti ir ūkiui saugoti', 'для випасання північних оленів і охорони господарства', 'do pasienia reniferów i pilnowania gospodarstwa'),
    'spitzwatch': ('as an alert watchdog and companion', 'tam, kad šie šunys būtų budrūs sargai ir palaikytų žmonėms draugiją', 'як пильного сторожа й компаньйона', 'jako czujnego stróża i towarzysza'),
    'asianhunt': ('to hunt in the mountains', 'medžioklei kalnuose', 'для полювання в горах', 'do polowań w górach'),
    'primitive': ('to hunt small game using sight, scent and hearing', 'smulkiems žvėrims medžioti, pasitelkiant regą, uoslę ir klausą', 'для полювання на дрібну дичину за допомогою зору, нюху й слуху', 'do polowań na drobną zwierzynę wzrokiem, węchem i słuchem'),
    'packhound': ('to hunt hares and other game in packs', 'kiškiams ir kitiems žvėrims medžioti skalikų būryje', 'для полювання на зайців та іншу дичину у зграї', 'do polowań w sforze na zające i inną zwierzynę'),
    'foxhound': ('to hunt foxes in packs', 'lapėms medžioti skalikų būryje', 'для полювання на лисиць у зграї', 'do polowań w sforze na lisy'),
    'largehound': ('to hunt deer and wild boar in packs', 'elniams ir šernams medžioti skalikų būryje', 'для полювання на оленів і диких кабанів у зграї', 'do polowań w sforze na jelenie i dziki'),
    'tracker': ('to track wounded game', 'sužeistiems žvėrims sekti', 'для пошуку пораненої дичини за слідом', 'do tropienia postrzałowej zwierzyny'),
    'pointer': ('to find game birds and point them out to hunters', 'tam, kad šunys aptiktų medžiojamuosius paukščius ir parodytų medžiotojui, kur jie slepiasi', 'щоб знаходити птахів і робити стійку для мисливця', 'do odnajdywania ptactwa i wystawiania go myśliwemu'),
    'versatile': ('as an all-round hunting dog that points, tracks and retrieves', 'įvairioms medžioklės užduotims – grobiui aptikti, sekti ir atnešti', 'як універсального мисливського собаку, що знаходить, вистежує й подає дичину', 'jako wszechstronnego psa myśliwskiego, który wystawia, tropi i aportuje'),
    'flusher': ('to find game birds and flush them out for hunters', 'medžiojamiesiems paukščiams surasti ir išbaidyti', 'щоб знаходити й піднімати на крило дичину для мисливця', 'do odnajdywania i płoszenia ptactwa dla myśliwych'),
    'retriever': ('to retrieve game from land and water', 'grobiui atnešti iš vandens ir nuo sausumos', 'щоб подавати дичину з суші й води', 'do aportowania zwierzyny z lądu i wody'),
    'waterdog': ('to work in water, retrieving ducks and helping fishermen', 'darbui vandenyje – antims atnešti ir žvejams padėti', 'для роботи у воді: подавати качок і допомагати рибалкам', 'do pracy w wodzie: aportowania kaczek i pomocy rybakom'),
    'companion': ('as a companion dog', 'žmonėms draugiją palaikyti', 'як собаку-компаньйона', 'jako psa do towarzystwa'),
    'court': ('as a companion in noble and royal households', 'didikams ir karališkųjų šeimų nariams draugiją palaikyti', 'як компаньйона знатних і королівських родин', 'jako towarzysza rodów szlacheckich i królewskich'),
    'sighthound': ('to chase fast game such as hares by sight', 'tam, kad šunys pasikliaudami rega vytųsi greitus žvėris, pavyzdžiui, kiškius', 'щоб наздоганяти швидку дичину, як-от зайців, покладаючись на зір', 'do pogoni za szybką zwierzyną, jak zające, przy użyciu wzroku'),
    'coursing': ('to hunt wolves, deer and other large game by sight', 'tam, kad šunys pasikliaudami rega medžiotų vilkus, elnius ir kitus stambius žvėris', 'для полювання на вовків, оленів та іншого великого звіра за допомогою зору', 'do polowań na wilki, jelenie i inną grubą zwierzynę przy użyciu wzroku'),
    'carriage': ('to run alongside horse-drawn carriages', 'bėgti šalia arklių traukiamų karietų', 'щоб бігти поруч із кінними екіпажами', 'do biegania obok powozów konnych'),
    'working': ('as a working and guard dog', 'tarnybai ir sargybai', 'як службового й сторожового собаку', 'jako psa użytkowego i stróżującego'),
}

SENTENCE = {
    'en': 'This breed comes from {country}, where it was bred {purpose}.',
    'lt': 'Ši veislė kilusi iš {country}. Ji buvo išvesta {purpose}.',
    'uk': 'Ця порода походить з {country}. Її вивели {purpose}.',
    'pl': 'Ta rasa pochodzi z {country}. Wyhodowano ją {purpose}.',
}

ACTIVITY = {  # by energy 1–5
    'en': ['Most are happy with about 30 minutes of gentle walks a day.',
           'Most are happy with 30–60 minutes of walks and play a day.',
           'Most do well on about an hour a day, with plenty of play.',
           'Most need 1–2 hours of activity a day, including some running.',
           'Most need 2 hours or more a day, plus a job for the brain.'],
    'lt': ['Daugumai šios veislės šunų per dieną pakanka apie 30 minučių ramiai pasivaikščioti.',
           'Daugumai šios veislės šunų kasdien pakanka 30–60 minučių pasivaikščiojimų ir žaidimų.',
           'Daugumai šios veislės šunų tinka maždaug valanda judėjimo per dieną. Daug laiko skirkite žaidimams.',
           'Daugumai šios veislės šunų kasdien reikia 1–2 valandų aktyvios veiklos. Dalį šio laiko skirkite bėgiojimui.',
           'Daugumai šios veislės šunų kasdien reikia bent 2 valandų aktyvios veiklos. Taip pat duokite jiems užduočių, kurios skatintų mąstyti.'],
    'uk': ['Більшості вистачає близько 30 хвилин спокійних прогулянок на день.',
           'Більшості вистачає 30–60 хвилин прогулянок та ігор на день.',
           'Більшості підходить близько години активності на день і багато ігор.',
           'Більшості потрібно 1–2 години активності на день, зокрема з бігом.',
           'Більшості потрібно 2 години й більше на день, а також завдання для розуму.'],
    'pl': ['Większości wystarcza około 30 minut spokojnych spacerów dziennie.',
           'Większości wystarcza 30–60 minut spacerów i zabawy dziennie.',
           'Większości służy około godziny aktywności dziennie i dużo zabawy.',
           'Większość potrzebuje 1–2 godzin aktywności dziennie, także biegania.',
           'Większość potrzebuje 2 godzin lub więcej dziennie oraz zadań dla umysłu.'],
}


def read_rows():
    rows = []
    for path in sorted(glob.glob(os.path.join(HERE, '*.tsv'))):
        with open(path, encoding='utf-8') as f:
            for n, line in enumerate(f, 1):
                line = line.rstrip('\n')
                if not line.strip():
                    continue
                p = line.split('\t') + [''] * 11
                bid, en, lt, uk, pl, kmin, kmax, energy, country, purpose, alias = p[:11]
                assert re.fullmatch(r'[a-z0-9-]+', bid), (path, n, bid)
                assert country in COUNTRIES, (path, n, country)
                assert purpose in PURPOSES, (path, n, purpose)
                kmin, kmax, energy = float(kmin), float(kmax), int(energy)
                assert 0 < kmin <= kmax <= 130 and 1 <= energy <= 5, (path, n)
                rows.append(dict(id=bid, names=dict(en=en, lt=lt, uk=uk, pl=pl), kg=[kmin, kmax], energy=energy,
                                 country=country, purpose=purpose, alias=[a.strip() for a in alias.split(',') if a.strip()]))
    ids = [r['id'] for r in rows]
    dupes = {i for i in ids if ids.count(i) > 1} | (set(ids) & set(EXISTING))
    assert not dupes, dupes
    return rows


def num(x):
    return int(x) if float(x).is_integer() else x


def build():
    rows = read_rows()
    ci = {lang: i for i, lang in enumerate(LANGS)}
    for lang in LANGS:
        out = []
        for r in rows:
            fact = SENTENCE[lang].format(country=COUNTRIES[r['country']][ci[lang]], purpose=PURPOSES[r['purpose']][ci[lang]])
            out.append({
                'id': r['id'], 'name': r['names'][lang], 'kg': [num(r['kg'][0]), num(r['kg'][1])], 'energy': r['energy'],
                'slide': fact + ' ' + ACTIVITY[lang][r['energy'] - 1],
                # Searched as well as the name: the English name and nicknames, so "Malinois" or "Lab"
                # finds the breed on every language's site.
                'also': ' '.join(([r['names']['en']] if lang != 'en' else []) + r['alias']),
            })
        extra = {bid: ' '.join(([en] if lang != 'en' else []) + [a for a in alias.split(',') if a]) for bid, (en, alias) in EXISTING.items()}
        js = ('// Generated by tools/breeds/build.py from the FCI breed list. Edit the .tsv files and run it again.\n'
              'window.ZQ_MORE_BREEDS = ' + json.dumps({'breeds': out, 'also': extra, 'popular': list(EXISTING) + POPULAR},
                                                       ensure_ascii=False, separators=(',', ':')) + ';\n')
        with open(os.path.join(ROOT, 'public', 'quiz', f'breeds.{lang}.js'), 'w', encoding='utf-8') as f:
            f.write(js)

    with open(os.path.join(HERE, 'breed-photos.csv'), 'w', encoding='utf-8', newline='') as f:
        w = csv.writer(f)
        w.writerow(['photo_file', 'breed_id', 'english_name', 'lithuanian_name', 'ukrainian_name', 'polish_name',
                    'country', 'adult_weight_kg', 'size', 'popular'])
        def size(k):
            m = (k[0] + k[1]) / 2
            return 'toy' if m < 5 else 'small' if m < 10 else 'medium' if m < 25 else 'large' if m < 45 else 'giant'
        for r in sorted(rows, key=lambda r: (r['id'] not in POPULAR, POPULAR.index(r['id']) if r['id'] in POPULAR else 0, r['names']['en'])):
            w.writerow([f"breed-{r['id']}.jpg", r['id'], r['names']['en'], r['names']['lt'], r['names']['uk'], r['names']['pl'],
                        COUNTRIES[r['country']][0], f"{num(r['kg'][0])}–{num(r['kg'][1])}", size(r['kg']),
                        'yes' if r['id'] in POPULAR else ''])
    print(f'{len(rows)} breeds → public/quiz/breeds.*.js and tools/breeds/breed-photos.csv')


if __name__ == '__main__':
    build()
