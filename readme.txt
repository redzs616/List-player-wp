=== Lejátszási Lista Player ===
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.22.0
License: GPL-2.0-or-later

Kategóriákba rendezett zenelejátszó WordPress oldalra, nyilvános lejátszás- és
like-statisztikával.

== Telepítés ==

1. A `pl-player` mappát töltsd fel a `/wp-content/plugins/` alá, vagy a
   `pl-player.zip`-et telepítsd a Bővítmények → Új hozzáadása → Bővítmény
   feltöltése menüponton.
2. Aktiváld a bővítményt. Aktiválás közben létrejön a két adatbázistábla
   (`wp_pl_events`, `wp_pl_likes`).
3. Az admin menüben megjelenik a **Lejátszó** menüpont.

== Frissítés ==

Nem kell kikapcsolni és nem kell törölni semmit:

1. Bővítmények → Új hozzáadása → **Bővítmény feltöltése**
2. Válaszd ki az új `pl-player.zip`-et → Telepítés most
3. A WordPress jelzi, hogy a bővítmény már telepítve van, és felajánlja a
   **„Jelenlegi felülírása a feltöltöttel"** gombot — ezt válaszd
4. Kész, aktív marad

A zenék, kategóriák, beállítások és a statisztika **nem érintett** — azok az
adatbázisban vannak, nem a bővítmény fájljaiban.

Ellenőrzés: a Bővítmények listán a **verziószámnak** meg kell egyeznie a
feltöltött ZIP verziójával.

== Automatikus frissítés GitHubról ==

Beállítás után a WordPress a Bővítmények listán ugyanúgy jelzi az új verziót,
mint bármelyik más bővítménynél.

Egyszeri beállítás:

1. Hozz létre egy GitHub tárolót (publikus a legegyszerűbb), pl. `pl-player`
2. Töltsd fel bele a bővítmény fájljait
3. Lejátszó → Beállítások → **GitHub tároló** mezőbe írd be
   `felhasznalonev/pl-player` formában, majd mentsd

Minden új verzió kiadása:

1. A `pl-player.php`-ban emeld a `Version:` értéket
2. GitHubon **Releases → Draft a new release**
3. Tag: a verziószám, pl. `v0.4.1` (a `v` elhagyható)
4. Csatolj hozzá egy `pl-player.zip` fájlt (Attach binaries) — ez a
   megbízhatóbb út, mert a ZIP-ben a mappanév pontosan `pl-player`
5. Publish release

A ZIP-et **így** kell elkészíteni:

    git archive --format=zip --prefix=pl-player/ -o pl-player.zip v1.2.3

FONTOS: a Windows PowerShell `Compress-Archive` parancsa **nem használható**.
Az visszaperjelet ír útvonal-elválasztónak (`pl-player\pl-player.php`), a ZIP
szabvány viszont perjelet ír elő. Linux szerveren a PHP az ilyen bejegyzést nem
könyvtárnak érti, hanem egyetlen furcsa nevű fájlnak — a frissítés ilyenkor
törli a régi könyvtárat, kicsomagol valami használhatatlant, és a bővítmény
eltűnik. Ellenőrzés a csomagoláskor:

    unzip -l pl-player.zip | grep -c '\\'

Ha ez nem nullát ad, a csomag hibás, ne add ki.

A WordPress 6 óránként ellenőriz. Azonnali ellenőrzéshez: Beállítások →
**Keresés most**.

Privát tároló esetén a `wp-config.php`-ba kell egy token:

    define( 'PLP_GITHUB_TOKEN', 'ghp_...' );

A token szándékosan nem az admin felületen állítható be — az adatbázisban
tárolt token egy adatbázis-szivárgással együtt kerülne illetéktelen kézbe.

== Fejlesztési állapot ==

Elkészült (1.22.0 — nagyítható hullámforma):

**A kiemelt panel hullámformájába bele lehet nagyítani.** A rajz alatti − és +
gombbal, gépen Ctrl + görgővel, telefonon két ujjal. Alatta egy vékony sáv mutatja,
a szám melyik része látszik; a sávot húzva a kép odébb csúszik.

* Nagyítva a tekerés is pontosabb: a csúszka ilyenkor csak a látható részt fogja át.
  Egy négy és fél órás mixnél egy lépés 16 másodperc helyett 0,2 másodperc.
* A kép követi a lejátszást. Ha valaki elhúzza máshová, ott marad, amíg a zene oda
  nem ér, vagy amíg nem ugrik a számban.
* Nagyításkor részletesebb rajz töltődik be. Ezt számonként egyszer kell elkészíteni:
  ha szerkesztő nagyít bele egy olyan számba, amelynek még nincs, a böngészője
  elkészíti. Addig a sima rajz nagyítódik.
* Telefonon a panel tartalma szerkesztőként belépve sem lóg ki kétoldalt.

Javítás (1.21.3):

* A címekben és a lejátszási listák nevében nem látszik többé HTML-kód
  (például `&#8211;` a gondolatjel helyén). Szűrés, keresés és lapozás után
  jelent meg, mert a lejátszó HTML-ként kódolt címet kapott, de szövegként
  írta ki.

Javítás (1.21.2):

* A tömeges import kihagyja azt a hangfájlt, amelyet már játszik egy bejegyzés —
  zeneszám, podcast epizód vagy más, a lejátszóba bevont tartalom, akkor is, ha
  az piszkozat vagy privát. Eddig csak a zeneszámokat nézte, ezért a podcastok
  hangfájljaiból mindig új, dupla szám készült. A más néven feltöltött, de
  bájtra azonos fájlt is felismeri. A táblázat kiírja és belinkeli, melyik
  bejegyzésben szól már a felvétel. A Lomtárban lévő bejegyzés nem számít.
* A lejátszó kategóriái (műfajai) a bevont tartalomtípusokra is
  beállíthatók, így egy podcast epizód is megjelenhet a műfaj-füleken.

Javítás (1.21.1):

* A kiemelt lista (hero) sorszáma saját helyet kap a lejátszógomb előtt.
  Eddig a sor bal belső margójában állt; ha a téma ezt !important-tal
  felülírta (a mixenet Divi CSS-e minden sort 13 px-re állít), a szám a
  gombra csúszott: alig volt olvasható, és a gomb bal negyede nem fogadta a
  kattintást. A szám most kattintás-átengedő és kicsit világosabb.

Új (1.21.0):

* Neon borító a borító nélküli számoknak: az Elemzés oldal új gombja
  („Neon borítók a borító nélküli számoknak”) a szerveren rajzol négyzetes
  borítót a megosztókép stílusában — cím, előadó, hossz, hullámforma, a szám
  saját színével. Hangot nem kell lejátszani, számonként kb. egy másodperc.
  Kinézetek: fotó a szám színű fénnyel, a szám színére festett fotó, rajzolt
  klubfények, cím alul, a műfaj színeiben (Techno hideg kék, House meleg
  narancs, Trance lila, Ambient lágy türkiz, EDM magenta), vagy vegyesen
  (számonként más, de mindig ugyanaz). A borító `_pl_generated_cover = neon`
  jelölést kap.
* Facebook-megosztásnál a neon borítós számok továbbra is a széles,
  1200×630-as képet küldik, nem a négyzetes borítót.
* Az elemzés „Borító készítése, ha nincs neki” pipája alapból ki van kapcsolva
  (korábban egy véletlen elemzés 20 spektrum-borítót tett fel).

Javítva (1.20.2):

* Lejárt belépési kulcs (nonce): ha a hallgató egy másik lapon kijelentkezett
  vagy újra belépett, vagy a lap egy napnál tovább volt nyitva, a WordPress a
  lap minden kérését 403-mal elutasította. Elveszett a lejátszás és a kedvelés,
  nem töltött a lista, és a hely mentése 15 másodpercenként hibát kapott. Most a
  lejátszó ilyenkor friss kulcsot kér (a WordPress `rest-nonce` műveletével), és
  megismétli a kérést; ha a hallgató már nincs belépve, vendégként küldi újra, és
  a hely mentése leáll.

Javítva (1.20.1):

* Az időszakos statisztika (összesítő számok, grafikon, hőtérkép) csak a még
  megjelent számokat számolja, mint a „minden idők” számlálók. Eddig egy törölt
  szám lejátszásai és kedvelései is benne voltak, így az „1 év” többet mutatott,
  mint a „minden idők”.

Elkészült (1.20.0 — részletes statisztika):

* A `[playlist_stats]` blokk időszakválasztót kapott (7 nap, 30 nap, 90 nap, 1 év,
  minden idők); a grafikon, a toplisták és a műfajok is az időszakhoz igazodnak.
  Az időszak és a lap valódi URL, egy kis szkript helyben cseréli a blokkot.
* Összesítő számok a blokk tetején: lejátszás, kedvelés, lejátszott számok, és a
  változás az előző, ugyanilyen hosszú időszakhoz képest.
* A toplisták lapozhatók (alapból 10 soronként, 50-ig: `limit`, `max`).
* Műfaj-bontás (az azonos nevű kategóriák egy sorban; gyűjtőkategóriák a
  Beállításokban kihagyhatók) és a legfrissebb mixek a megjelenésük óta.
* Az admin statisztika oldal: egyedi hallgatók, átlagos hallgatási idő
  lejátszásonként, végighallgatás, napszak és a hét napjai szerinti hőtérkép,
  a 15 legtöbbet hallgatott szám hallgatási görbéje és hogy hol száll ki a
  hallgatók fele, a legfrissebb mixek napi átlaga.
* Új mérés: a hallgatott másodpercek dátummal is naplózódnak (`listen` esemény),
  és a lejátszó jelzi, ha egy szám a végéig ment (`complete`). Ezek az 1.20-tól
  gyűlnek; korábbra csak az összesített számláló van.
* Javítva: a blokk saját oldalsó belső margót kapott, mert a Divi modul negatív
  margója miatt a helyezésszámok és a lájkszámok a két szélen félig levágódtak.
* A blokkot tartalmazó lap a LiteSpeed gyorsítótárban legfeljebb egy óráig áll.

Elkészült (1.19.0 — megosztás borítóval és rövid linkkel):

* A megosztott szám linkje (`?plp_track=…`) mostantól a szám saját előnézetét
  adja a Facebooknak, Messengernek és a többieknek: a szám címét, leírását,
  saját címét (`og:url`) és a borítóját. Eddig a SEO-bővítmény a lejátszóoldal
  közös adatait írta ki, ezért minden megosztott szám ugyanúgy nézett ki.
  A kanonikus link nem változik, a keresőknek továbbra is egy oldal.
* Borító nélküli számhoz a bővítmény saját, 1200×630-as képet rajzol: a beállított
  háttérképen (vagy a SEO-bővítmény alapképén, ha az sincs, sötét neon háttéren)
  a szám címe neonnal, hossza, kategóriái, hullámformája és a lejátszó betűs-színes
  jele. Egyszer készül el, a feltöltések `pl-player/share` mappájába; ha a cím
  vagy a háttér változik, újat rajzol. GD és FreeType kell hozzá; a két betűtípus
  (Russo One, Inter; SIL OFL) a bővítményben van.
* Rövid link: `/m/123`. A Beállítások → Megosztás → „Rövid linkek oldala” oldalra
  visz a számmal. Ha az oldal ki van választva, a megosztás gomb ezt adja;
  lejátszási listából vagy keresésből megosztva marad a teljes link.

Elkészült (1.18.2 — a lejátszó követi a bejegyzés hangfájlját):

* A nem a bővítményben létrehozott bejegyzéseknél (például podcast) a lejátszó
  eddig csak egyszer olvasta ki a hangfájl címét: ha később kicserélted a fájlt
  a bejegyzésben, továbbra is a régit kérte. Mostantól mentéskor újra elolvassa
  az `enclosure` mezőt és az `[audio]` kódot. Elég a bejegyzésen a „Frissítés”.
* Olyan fájlra, amely nincs meg a feltöltések között, nem vált át, így egy
  elavult kód nem némít el egy működő számot.
* A „Lejátszó” menüben létrehozott számoknál semmi nem változik.

Elkészült (1.18.1 — a hullámforma magassága):

* A téma vagy az egyéni CSS, ha minden csúszkát rögzített magasságra állít
  (!important-tal), már nem nyomja laposra a hullámformát: az megtartja a 64 pixelt.

Elkészült (1.18.0 — hullámforma a kiemelt panel csúszkája helyén):

**A kiemelt panel csúszkája mögött a szám hangrajza látszik.** A lejátszott rész
a kiemelő színt kapja, és egy függőleges vonal mutatja, hol tart a lejátszás. A
jelölők ugyanarra a rajzra esnek, kattintásra és húzásra ugyanúgy teker.

* A rajzot számonként egyszer kell elkészíteni, utána a szerver tárolja. Ha
  szerkesztő indít el egy olyan számot, amelynek még nincs, a böngészője elkészíti.
  Az összes egyszerre: Hangelemzés oldal → „Hiányzó hullámformák elkészítése”.
* Nem kell hozzá a teljes fájl: a szerver 240 rövid mintát vág ki belőle (kb. 5 MB).
* Csak a feltöltések mappájában lévő MP3-hoz készül; más számnál marad a csúszka.
* A képernyő alján a fényhullámok éle neonként világít, és minden ütemnél
  szikrák repülnek fel a csúcsokról.

Elkészült (1.17.0 — fényhullámok az oszlopok helyett a képernyő alján):

**Az ambiens vizualizáció új külsőt kapott.** A forgó oszlopgyűrű helyett három
rétegben úszó fényhullám mozog a zenére: középen a basszus, a szélek felé a magas
hangok. A lábdob ütésére az egész megemelkedik, és fénygyűrű fut ki a szélek felé.

* A színt továbbra is a szóló szám adja.
* Takarékosabb: kis felbontású vászon (legfeljebb 960 képpont széles), mindenhol
  30 képkocka másodpercenként, maszk, elmosás és árnyék nélkül.
* Az ütem felvillanása legfeljebb másodpercenként 3-4, és lágy.
* Az `equalizer` értékei és a beállítás kapcsolója nem változott.

Elkészült (1.16.2 — a jelölő-gyorsbillentyű a csúszka használata után is működik):

Igazi Chrome-ban derült ki: tekerés után a fókusz a lejátszási (vagy hangerő-)
csúszkán marad, és a gyorsbillentyű ezt gépelésnek vette, így nem tett jelölőt,
a Chrome pedig kicsinyített. Mostantól csak a szöveges mezők (kereső, névmező,
szövegdoboz) tiltják le; a szóköz és a nyilak a régi szabály szerint működnek.

Elkészült (1.16.1 —az alsó sáv listapanelje a sáv fölött nyílik; telefonon/tableten szerkesztőnek nem látszik a hangerő):

Az 1.16.0 élesítése után: a sáv listapanelje örökölte a lejátszók panelének
`top: 12px` értékét, ezért a sáv tetejére préselődött; és 900 px alatt a hangerő
csúszkája a szerkesztőknek megjelent (`.plp-bar input[type="range"]` erősebb volt).

Elkészült (1.16.0 — listához adás és jelölő az alsó sávban, jelölő-gyorsbillentyű):

**Az alsó, rögzített lejátszósávban a keverés és az ismétlés gomb között két új
gomb van, mindkettő az éppen szóló számra.** A „Hozzáadás lejátszási listához”
ugyanazt a panelt nyitja, mint a számsor ≡+ ikonja (meglévő listák, „már benne
van”, új lista), csak a sáv fölött, így akkor is elérhető, ha a lejátszó nincs
a képernyőn vagy egy zárt fülön van. Csak szerkesztőknek jelenik meg. A „Jelölő ide”
ott tesz jelölőt, ahol a lejátszás tart; csak annak látszik, aki a számot
szerkesztheti (a /me útvonal dönt, mint a panel jelölőszerkesztőjénél). Telefonon
a két gomb a csúszka sorába kerül, a keverés, az ismétlés és a hangerő ott
továbbra sem látszik.

**A jelölő gyorsbillentyűvel is letehető**, alapból Ctrl+Shift+- (Beállítások →
Jelölők; üresen hagyva kikapcsol). Nem fut, amíg szövegmezőbe gépelnek, és nem
nagyítja a lapot. A sima Ctrl+- továbbra is a böngésző kicsinyítése.

**A jelölő visszajelzése „Jelölő hozzáadva: 24:38”, és pár másodperc múlva
eltűnik.** Eddig „Jelölő: 24:38” maradt kint, ami úgy festett, mintha a jelölő
nem oda került volna, ahol a lejátszás tart.

**Rácsnézet (`layout="grid"`):** a borító blokk lett, így az `aspect-ratio` hat:
nem lóg ki a kártya a sorból, és mobilon sem üres a borító. A lenyitható
(fejezetes) cím is középre kerül, mint a sima.

Elkészült (1.15.0 — folytatás másik eszközön):

**A bejelentkezett hallgató ott folytathatja telefonon, ahol a gépen abbahagyta.**
A lejátszó a számot, a másodpercet és a lejátszót (melyik lista az oldalon)
a fiókhoz menti (`plp_resume` user meta, `GET`/`POST plplayer/v1/me/resume`):
lejátszás közben 15 másodpercenként, indításkor, szünetkor, és amikor a lap
háttérbe kerül vagy bezárul. Betöltéskor, illetve amikor egy szüneteltetett
lapra visszatér, a legfrissebb mentett helyet tölti be szüneteltetve. Ha a szám
nincs a listában, azonosító alapján lekéri. Vendégeknél nem változik semmi.

Elkészült (1.14.2 — a vegyes lejátszó lapozása, a rendezés és a demó oldalak javítása):

**A több típusú lejátszó (például podcast és szám együtt) a „Több" gomb, a keresés
és a szűrés után is mindkét típust mutatja.** Eddig a böngésző csak az első
típust küldte a szervernek, ezért a második oldaltól csak podcast jött, és az
elemek egy része kimaradt. A szerver most vesszővel elválasztott típuslistát
fogad (`post_type=podcast,pl_track`), a nem engedélyezett nevet pedig eldobja.

* Azonos időbélyegű elemeknél az azonosító dönt a sorrendben (dátum, cím,
  lejátszás, like és menü szerinti rendezésnél is), így két oldal között nem
  ismétlődik és nem marad ki szám.
* A `pl_playlist` tartalomtípus végleg kikerült a forrástípusok közül: nem
  jelenik meg a Beállításokban, és egy régi mentett érték sem számít.
* A demó oldalak „elkészült" üzenete már csak az újonnan létrehozott oldalakat
  számolja, a meglévőt nem.

Elkészült (1.14.1 — az ambiens vizualizáció kikapcsolható, és telefonon nem akaszt):

**Az `equalizer="no"` végre kikapcsolja az ambiens vizualizációt.** Eddig a
képernyő alján futó vászon minden lejátszós oldalra kikerült, a beállítástól
függetlenül. Most csak akkor jelenik meg, ha az oldal valamelyik lejátszóján be
van kapcsolva. `equalizer="no"` mellett nincs vászon, nem jön létre hangelemző
(AudioContext), és nem fut rajzolás sem.

* Új kapcsoló: Lejátszó → Beállítások → Megjelenés → Ambiens vizualizáció.
  Kikapcsolva az egész oldalon eltűnik, a Divi-modulos lejátszókon is, mert
  azoknak nincs saját equalizer mezőjük.
* Sokkal könnyebb rajzolás. A ragyogást eddig elmosás (shadowBlur) adta, sávonként
  és képkockánként: telefonméretben egy asztali gépen is ~11 ms ment el egy
  képkockára a 16,7-ből, telefonon ez megakasztotta az oldalt. Most egy halvány,
  széles vonal adja a ragyogást, a vászon felbontása korlátozott, a színek
  egyszer számolódnak, és telefonon 30 képkocka/mp a keret (36 sáv). Mérve
  telefonnézetben: ~3,5 ms helyett ~0,8 ms egy képkocka, feleannyi képkockával.
* Ha lejátszás közben egy vizualizáció nélküli lejátszó számára váltasz, a vászon
  elhalványul, nem marad rajta megfagyott kép.
* `equalizer="always"` csökkentett mozgás mellett is látszik (eddig a stíluslap
  elrejtette, a rajzolás közben láthatatlanul futott).

Elkészült (1.14.0 — demó oldalak, és a popup a saját listáját mutatja):

**A „Külön ablakban" gomb azt nyitja meg, amit a lejátszó mutat.** Eddig a
felugró ablak csak a kategóriát kapta meg, így minden gomb a teljes könyvtárat
nyitotta — benne a hang nélküli elemekkel is. Most a forrástípus (`post_type`),
a lejátszási lista (`playlist`) és a rendezés (`orderby`, `order`) is átmegy;
a lejátszási lista a saját sorrendjében jelenik meg, a nem publikus lista
továbbra sem látszik.

* Ha egy másik lejátszó (például másik fül) száma szól, a gomb nem állítja le:
  a zene az oldalon szól tovább, a felugró ablak a kért listát mutatja.
* A felugró ablak nem keresi a végtelenségig az átadott számot, ha az nincs a
  listájában — pár másodperc után feladja.

* Új szakasz a Lejátszó → Kézikönyv oldalon: minden elrendezésből egy
  kattintással készül egy oldal a saját zenéiddel — kiemelt panel, kártyás
  rács, tömör lista, popup lejátszó, lejátszási listák, toplista.
* Így egymás mellett látod őket a valódi tartalmaddal, és eldöntheted, melyik
  kell, ahelyett hogy leírásból találgatnál.
* Ezek is privátak: csak bejelentkezve látszanak, a látogatók nem találnak
  rájuk.
* Kétszer futtatva nem készít másolatokat — a meglévőt megtalálja, és a
  táblázatban „Megnézem" linkként mutatja.

Elkészült (1.13.0 — ambiens vizualizáció, és közzétehető kézikönyv):

**Az ekvalizér elköltözött a panelből.** Ott egy kis téglalapként ült a cím mellett,
csak a bal oldalon jelent meg, és villogott. Mostantól az egész oldal alján fut,
a tartalom mögött:

* **A képernyő aljáról emelkedik fel**, teljes szélességben, felfelé elhalványodva —
  nincs kemény felső éle, beleolvad az oldalba.
* **Enyhe perspektívában forgó gyűrű.** A sávok egy ellipszis mentén állnak, aminek a
  középpontja a képernyő alja alatt van, és lassan körbefordul. A hátul lévő sávok
  kisebbek és halványabbak, az elöl lévők nagyobbak és világosabbak — ez adja a
  térhatást. Nincs hozzá külső könyvtár, a vetítés kézzel van kiszámolva.
* **A villogás megszűnt.** A sávok mostantól gyorsan felugranak, de lassan esnek
  vissza, ahogy egy igazi műszer — korábban képkockánként ugrált a teljes érték.
  Mérve: a képkockánkénti ingadozás 100%-ról 8%-ra csökkent.
* Lekerekített, izzó sávok, a szóló szám színére hangolva — ugyanaz a szín, ami a
  kiemelt panel hátterét is adja.
* Csökkentett mozgást kérő látogatónál nem fut.
* A régi, panelen belüli változat megmaradt: `equalizer="hero"`.

Új: **közzétehető kézikönyv.** A teljes leírás — minden shortcode, paraméter és
beállítás — mostantól oldalként kitehető az oldaladra.

* Új `[playlist_manual]` shortcode, ami a telepített verzióhoz igazodva rendereli a
  kézikönyvet. Nem avul el a frissítésekkel, mert a tartalmat a bővítmény adja.
* Új **Lejátszó → Kézikönyv** admin oldal: egy kattintással létrehozza az oldalt, és
  be is teszi a kiválasztott menükbe (fejléc, lábléc, bármelyik).
* Az oldal alapból **privát** — csak bejelentkezve látható, és a menüben is csak annak
  jelenik meg, aki jogosult elolvasni. A látogatók nem látják.
* Saját, témafüggetlen stílus, hogy bármelyik sablonban ugyanúgy nézzen ki.

Elkészült (1.12.0 — megosztás a lejátszóba, és designolt háttér):

**A megosztás eddig a szám saját oldalára mutatott**, nem oda, ahol hallgatod.
Aki megkapta a linket, elkerült a lejátszódtól — a listából, a keresésből, a
panelből, amit épp használtál. Mostantól a megosztás **a lejátszó oldalát** adja,
azzal a számmal elindítva.

* A link a jelenlegi oldal címe kiegészítve a szám azonosítójával, például
  `/zenelejatszo/?plp_track=684086`.
* **A meglévő paraméterek megmaradnak**, tehát ha egy lejátszási listát nézel, a
  megosztott link is azt a listát nyitja meg:
  `?plp_list=nyari-mix&plp_track=303`
* A link megnyitásakor a lejátszó **azt a számot választja ki**, nem az elsőt, és
  odagörget. A böngésző gesztus nélkül nem mindig engedi magától elindulni — ilyenkor
  a lejátszó kiírja, hogy koppints rá.
* Ha a megosztott szám **nincs a listában** — mert a link másik kategóriát, keresést
  vagy egy későbbi oldalt mutat —, a lejátszó lekéri azonosító alapján, és a lista
  tetejére teszi. Új `include` paraméter a `tracks` végponton.
* Ha két lejátszó van egy oldalon, csak az első kezeli a linket; a második nem szúr
  be duplikált sort.

Új: **designolt háttér a kiemelt panelen.** Eddig egy lapos sötét felület volt a
homályosított borítóval. Mostantól:

* két eltolt színfolt, a **szám saját színére hangolva** — így a panel felveszi
  annak a felvételnek a színét, ami épp szól. A második folt el van forgatva a
  színkörön, ettől nem egyszínű fátyolnak látszik.
* finom **filmszemcse**, ami megtöri a nagy színátmenetek sávosodását 8 bites
  kijelzőn. Beágyazott, tehát nem kér külön fájlt.
* megvilágított felső él és vetett árnyék, így a panel **ráül** az oldalra, nem
  pedig rá van festve
* az olvashatósági fátyol szándékosan egyenetlen: lent és balra erősebb, ahol a
  cím és a gombok vannak, jobbra fent világosabb — így a szín nem fullad meg
* a homályosított borító 0,55-ről 0,42-re halkult, mert a panelnek már van saját
  színe alatta

Javítva (1.11.0 — a csúszka megakadása, és kattintható fejezetek):

**A csúszka húzás közben visszaugrott** a lejátszási pozícióra, jobbra és balra
egyaránt. Az ok: a csúszkát a `:active` CSS állapot védte a visszaírástól, az
viszont **elveszik**, amint a mutató húzás közben kicsúszik a csúszka dobozából.
Onnantól a másodpercenkénti `timeupdate` visszaírta a tényleges lejátszási
pozíciót — a gomb elszakadt az ujjadtól, és megállt egy ponton.

* A `:active` helyett explicit húzás-jelző, amit mutató-események vezérelnek.
  Ez nem tud „elveszni" a húzás közepén.
* A tényleges tekerés **felengedéskor** történik, egyszer. Eddig minden
  elmozdulásra újratekert, ami hálózatról érkező fájlnál akadozást okoz — a
  húzás emiatt is küzdött ellened. Húzás közben az időkijelző követ, tehát
  látod, hová tartasz.
* A kiemelt panel és az alsó sáv csúszkája húzás közben együtt mozog, így
  felengedéskor egyik sem ugrik.
* Billentyűzettel (nyilakkal) ugyanúgy működik.
* Ha a mutatót a csúszkán kívül engeded fel, a húzás akkor is rendesen lezárul.

Új: **kattintható fejezetek a csúszka alatt** a kiemelt panelen. A csúszkán
lévő vonalkák megmutatják, *hol* vannak a jelölők; ezek megmondják, *mik*, és
rájuk lehet kattintani. Vízszintesen, sorba tördelve — mert közvetlenül fölöttük
a csúszkán is vízszintesen fut az idő. Sok jelölőnél a csík görgethető, tehát egy
hosszú tracklista nem tolja le a lejátszót a képernyőről.

Javítva (1.10.1 — a csúszkák megfoghatósága):

Mindhárom csúszkának **maga a vékony vonal volt a fogható területe**: a kiemelt
panelé 5 képpont, az alsó sávé és a hangerőé 4 képpont magas. Ujjal ezt eltalálni
gyakorlatilag lehetetlen volt. Ez elnézés volt, nem szándék — hiányzott a
`::-webkit-slider-runnable-track` szabály, így a látható vonal maga az input volt.

* A vékony vonal átkerült a track pszeudo-elemre, tehát **a látvány változatlan**,
  de a fogható sáv magas lett: kiemelt panel 5 → **28 képpont**, alsó sáv és
  hangerő 4 → **26 képpont**.
* **Érintőképernyőn 44, illetve 40 képpont** — a 44 pont az ajánlott minimum
  érintőcélpont. Ez nem képernyőméret szerint dől el, hanem beviteli mód szerint
  (`pointer: coarse`), tehát egy fekvő tablet is megkapja.
* A gomb 15 → 16, érintésnél 20 képpontra nőtt.
* **A csúszka húzása többé nem görgeti az oldalt** telefonon (`touch-action`).
  Eddig egy vízszintes húzás könnyen függőleges görgetésbe csúszott át.
* A hangerő 80 → **110 képpont széles**, tehát egy adott hangerő beállítása
  kevesebb pontosságot kíván.
* A fejezetjelölők pontosan a vonal közepére kerültek. A csúszka sorbeli
  elhelyezése miatt volt egy pár képpontos elcsúszás.
* Billentyűzettel fókuszálva mostantól látszik a fókuszkeret.

Elkészült (1.10.0 — válogatott listák egy oldalon, és a hozzáadás panel):

* A `[playlist_index]` új **`lists`** paramétere: felsorolod, mely listákat
  akarod kitenni, slug vagy ID alapján, vesszővel — és a megadott sorrend
  érvényesül, nem az ábécé. Üresen hagyva továbbra is mindet kiteszi.
  Például: `[playlist_index lists="nyari-mix,retro-szett,chill"]`
* Új **`exclude`**: mindet kiteszi, kivéve a felsoroltakat.
* Új **`orderby`**: `title` (ábécé), `date` (legújabb elöl) vagy `tracks`
  (legtöbb számot tartalmazó elöl). Mindegyiknek megvan a maga természetes
  iránya, az `order` csak akkor kell, ha szembe akarsz menni vele.
* Ha egy megnevezett lista nem található (elírás, vagy nincs közzétéve), a
  blokk ezt írja ki — nem azt, hogy „még nincs lejátszási lista". Az előbbi
  üzenet a Beállítások felé küldött volna, holott a shortcode-ban van a hiba.

Javítva: a „hozzáadás lejátszási listához" panel eddig nyitva maradt a mentés
után, és **az előző számhoz kötve**. Így ha közben másik zenére léptél, a
következő kattintás az előzőt tette egy újabb listába. Mostantól:

* mentés után a panel **becsukódik**, és a lista alatti állapotsorban
  megjelenik, hogy melyik szám melyik listába került — tehát látszik a
  visszajelzés, csak nem egy útban lévő panelen
* ugyanez új lista létrehozásánál is
* ha másik számra váltasz, a panel akkor is becsukódik, bármitől is nyílt ki

Elkészült (1.9.0 — duplikátumok tömeges lomtárazása):

* **Jelölőnégyzetek a duplikátum jelentésben**, és egy „Kijelöltek lomtárba"
  gomb a táblázatok fölött és alatt is — hosszú listánál ne kelljen
  visszagörgetni.
* **„Csak a biztos egyezések kijelölése"** egy kattintással: ez kizárólag az
  „Ugyanaz a hangfájl" csoportokat jelöli ki. A másik két szint találgatás,
  azokat szándékosan nem nyúlja meg.
* Csoportonként fejlécben egy kijelölő négyzet, ami követi a saját sorait
  (részleges kijelölésnél félig behúzott állapot).
* **A megtartásra javasolt példány nem is kap jelölőnégyzetet.** Így egy
  csoportot elvileg sem lehet teljesen kiürteni.
* **Lomtár, nem törlés.** A WordPress saját lomtárába kerül, tehát egy
  kattintással visszaállítható, amíg nem ürítesz lomtárat.
* A megerősítő kérdés megmondja, mennyi bejegyzésről van szó, és külön
  kiemeli, ha közte **nem a bővítmény saját zeneszáma** van — például podcast
  epizód, aminek saját linkje és RSS bejegyzése van.
* A sorokon és a táblázatok fölött is jelezzük, ha meglévő tartalom kerülne
  lomtárba, és ott ajánljuk a törlés nélküli megoldást: a Beállításokban vedd
  ki a pipát az egyik tartalomtípusnál.
* A művelet után kiírja, hány bejegyzés került lomtárba, és hányat hagyott ki.

A szerver a beküldött azonosítókat **kérésnek tekinti, nem utasításnak**: újra
felépíti a jelentést, és csak azt teszi lomtárba, amit az *abban a pillanatban*
is fölös példányként jelöl, és amire van törlési jogosultságod. Így egy régóta
nyitva hagyott fül vagy egy kézzel átírt kérés nem tud tetszőleges bejegyzéshez
hozzáférni.

Elkészült (1.8.0 — jelölők hallgatás közben, a lejátszóból):

* **„Jelölő ide" gomb a kiemelt panelen.** Hallgatás közben odarakod a
  jelölőt, ahol épp jár a zene — nem kell az admin felületre menni. A jelölő
  azonnal mentődik, nem kell külön mentést nyomni.
* Alatta a jelölők listája: a **időre kattintva odaugrik**, a névbe írhatsz,
  az X törli. A név a mezőből kilépve vagy Enterre mentődik, nem
  betűnként.
* A jelölősáv és a szám alatti fejezetlista rögtön követi a változást,
  újratöltés nélkül.
* Csak annak látszik, aki **szerkesztheti azt a felvételt**. Látogató nem
  látja, és nem is tud írni: a mentés poszt szintű jogosultságot ellenőriz,
  nem csak bejelentkezést.
* A gomb megjelenítéséről nem a PHP dönt, hanem egy REST kérdés a betöltés
  után. Ez azért fontos, mert page cache mellett a szerveroldali eldöntés az
  egyik látogató válaszát égeti bele a következő oldalába — vagy megmutatná a
  gombot annak, akinek nem jár, vagy elrejtené attól, akinek jár.

Ismert korlát: ha a gyorsítótár egy bejelentkezett szerkesztőnek is vendég
oldalt szolgál ki, a gomb nem jelenik meg. A WordPress REST cookie-alapú
azonosításához nonce kell, az pedig nem lehet gyorsítótárazott HTML-ben. A
LiteSpeed Cache alapból nem gyorsítótáraz bejelentkezett felhasználónak, tehát
ez a gyakorlatban nem szokott előfordulni.

Javítva (1.7.2 — kirakott lejátszási listák):

* **A lista neve látszik ott, ahol eddig a kategóriák.** Ha egy oldalra
  `[playlist_player playlist="..."]`-t teszel, felül eddig a teljes
  kategória-navigáció jelent meg „Összes" gombbal. Egy lista nem szűrő, tehát
  most a lista neve és a számok darabszáma áll ott. Az `nav="no"` továbbra is
  eltünteti ezt a sort is.
* **A lista eddig szétesett az első lekérés után.** A lista azonosítója nem
  utazott a REST kérésekkel, így egy keresés, egy kategóriakattintás vagy a
  „Továbbiak" gomb csendben az egész zenetárra váltott. Innentől minden
  lekérés a listán belül marad.
* A rendezés választó listamódban eltűnik. A lista saját sorrendje felülírja a
  rendezést, tehát egy olyan legördülő volt kitéve, ami semmit nem tett.
* Ha a megnevezett lista nem létezik (elírás, vázlat, kukázott), a lejátszó
  üres marad. Eddig ilyenkor **az egész zenetárat** kilistázta.
* Vázlat állapotú lista tartalmát kívülről nem lehet kiolvasni. A lista
  azonosítója most nyilvános REST paraméter is, ezért a feloldás jogosultságot
  ellenőriz.

Javítva (1.7.1 — a kiemelt panel play gombja):

* **A kiemelt panel nagy play gombja nem indította el a zenét.** A fejezetek
  lenyitásához felvett `toggle` nevű változó a JavaScript változó-felhúzása
  miatt elárnyékolta az ugyanígy hívott `toggle()` függvényt, így a gomb
  `TypeError`-ral elhalt, még mielőtt bármi történt volna. A változó új nevet
  kapott, és a fájlban minden más ilyen névütközést is átvizsgáltunk.
* Az ekvalizér többé nem tudja elvenni a hangot. A hangelemző eddig akkor is
  bekötötte magát, ha az `AudioContext` nem futott — ilyenkor a hang egy halott
  gráfba folyt, és nem volt visszaút. Innentől a bekötés csak futó
  hangkörnyezetben történik meg, egyébként az ekvalizér kimarad, a zene szól.
* A hangelemző gráf kizárólag a lejátszás **előtt** épül fel. Eddig a
  `play` eseményből is megkísérelte — egy már szóló elemre kapcsolódva a
  Chrome csendet ad vissza.
* Ha a lejátszás mégis elhasal, azt a lejátszó kiírja. Eddig a hibát csendben
  elnyelte, ezért látszott úgy, hogy a kattintásra semmi nem történik.
* A kiemelt panel által előre kiválasztott szám indításakor megjelenik az alsó
  ragadós sáv is. Eddig ez az egy útvonal kihagyta.
* A számok sora tördelhető lett, így a fejezetlista a sor alá kerül, nem
  szorul be a cím és a gombok közé.

Elkészült (1.1.0 — saját lejátszási listák és élő ekvalizér):

* Új **Lejátszási listák** tartalomtípus a Lejátszó menü alatt. Adsz neki egy
  nevet, és kézzel összeválogatod, mely számok legyenek benne, milyen
  sorrendben.
* A szerkesztőben kereső a jobb oldalon, a kiválasztott lista a bal oldalon
  fogd-és-vidd sorrendezéssel. A sorok mutatják a borítót, előadót és hosszt.
* A listák oszlopában ott a kész shortcode, egy kattintással kimásolható
* Új `playlist` paraméter: `[playlist_player playlist="nyari-mix"]`. A lista
  saját sorrendje érvényesül, a kategória és a rendezés nem számít.
* A Divi modulban is választható legördülőből, a számok darabszámával
* Törölt vagy nem lejátszható szám a listában pirossal jelenik meg, nem
  csendben tűnik el

* **Élő ekvalizér** a kiemelt panel hátterében: a Web Audio API-val a tényleges
  hangból számolja a sávokat, nem előre gyártott animáció. Lejátszáskor
  beúszik, megállításkor kiúszik.
* Az ekvalizér a kiemelő színt veszi fel, és a `equalizer="no"` paraméterrel
  kikapcsolható
* Csökkentett mozgást kérő beállítás mellett nem animál

Fontos az ekvalizérről: a hangelemzéshez a böngészőnek hozzá kell férnie a
hangfájl tartalmához. Ha a fájl más domainről jön CORS fejlécek nélkül, az
elemző csendet lát — ilyenkor a sávok egyszerűen nem jelennek meg, a hang
viszont szól. Ez tudatos döntés: a lejátszást soha nem áldozzuk fel egy
díszítésért.

Javítva: a popup gomb eddig a keresősor belsejében volt, így `search="no"
sort="no"` mellett eltűnt vele. Most akkor is megjelenik.

Elkészült (9. fázis — Divi modul):

* Saját Divi modul: a Divi Builder modullistájában megjelenik a
  **Lejátszási lista player**, shortcode írása nélkül
* Kattintással állítható: kategória (legördülőben a valós kategóriafa,
  behúzott alkategóriákkal), tartalomtípus, sorrend, elemszám, elrendezés,
  oszlopszám, kategória-navigáció és a látszó kategóriák száma, keresőmező,
  rendezés választó
* A kiemelő szín a Tervezés fülön, Divi natív színválasztójával
* Az oszlopszám csak rács nézetnél, a kategória-limit csak bekapcsolt
  navigációnál jelenik meg
* A shortcode változatlanul működik — a modul ugyanazt a renderelőt hívja,
  csak más bejárat hozzá

Elkészült (8. fázis — nyilvános statisztika és hallgatási mélység):

* Hallgatási mélység mérése: a lejátszó jelenti a tényleges hallgatott
  másodperceket, és hogy a szám 20 szeletéből melyik ment le. Tekerésnél az
  átugrott részek nem számítanak.
* Az adat `navigator.sendBeacon`-nal megy, tehát nem blokkolja az oldalt, és
  akkor is megérkezik, ha a látogató bezárja a fület
* Új tábla: `wp_pl_segments` (adatbázis séma 2-es verzió). Frissítéskor magától
  létrejön, nem kell újraaktiválni.
* A kiemelt panelen megjelenik az összes hallgatott idő és a visszatartási
  görbe — látszik, hol esnek ki a hallgatók
* Új `[playlist_stats]` shortcode: nyilvános top listák és forgalmi grafikon,
  egy önálló „Legnépszerűbb mixek" oldalhoz
* Beállításokban külön kapcsoló a hallgatási adatokra és a forgalmi trendre,
  ha valamelyiket nem szeretnéd kitenni
* A Beállításokban megjelent egy igazi **Frissítés most** gomb, ami el is
  végzi a frissítést, nem csak ellenőriz

Fontos: a mérés kliensoldali, tehát elvben hamisítható. Aggregált, nyilvános
megjelenítéshez ez elfogadható, a percenkénti kérés-limit ugyanúgy véd. Pénzben
elszámolt jogdíjhoz nem lenne elég.

Adatkezelés: a hallgatási mélység új mérés, érdemes egy sorral megemlíteni az
adatkezelési tájékoztatóban. Minden tárolt érték összesített, látogatóhoz nem
köthető.

Elkészült (7. fázis — statisztika képernyő):

* **Lejátszó → Statisztika** képernyő
* Összesítő kártyák: összes lejátszás, összes kedvelés, ma, utolsó 7 nap,
  lejátszható számok
* Napi lejátszás-grafikon 7 / 30 / 90 napos váltóval. Az idősor a site
  időzónájában vág napot, nem UTC-ben — különben minden nap eltolódna.
* Top 20 legtöbbet hallgatott és top 20 legkedveltebb, szerkesztő linkkel
* A periódus nyertesei: az adott időszakban legtöbbet hallgatott 10 szám
  (ez az esemény naplóból jön, nem az összesített számlálóból)
* Kategóriánkénti bontás arányjelző sávval
* CSV export minden lejátszható számról, Excel-kompatibilis kódolással

Mobil javítások (0.6.1 és 0.6.2), valós méréssel ellenőrizve 375x813-on:

* A ragadós sáv 163 pixel magas telefonon, és eddig alá esett a lista vége.
  Most az oldal helyet tart neki, elfordításnál újraszámolva.
* iPhone-on a sáv a home indikátor fölé kerül (safe-area)
* A kategória-sáv vízszintesen csúszó szalag lett: 278 pixelről 36-ra
* A kiemelt panel 575 pixelről 466-ra
* A kereső és a rendezés egy sorba került, további 40 pixel
* 480 pixel alatt szűkebb sorok; a lejátszásszám a sorokból a panelre kerül
* Javítva: a lejátszósáv magától felugrott a következő oldalon. A kiemelt
  panel betöltéskor kiválaszt egy számot, és ez úgy mentődött el, mintha a
  látogató hallgatta volna. Mostantól csak tényleges lejátszás után ment.


Elkészült (6. fázis — borító nélküli számok és sok kategória kezelése):

* Helyettesítő borító a kép nélküli számokhoz: a bejegyzés azonosítójából
  származó saját szín és a cím kezdőbetűje, tehát minden szám külön arcot kap
  egyforma szürke négyzetek helyett
* A kiemelt panel háttere borító nélkül is felveszi ezt a színt, nem marad lapos
* `nav_limit` paraméter: alapból 12 kategória látszik, a többi egy „További N
  kategória" gomb mögé kerül. Az épp kiválasztott kategória mindig látható.
* `nav_taxonomy` paraméter: a navigáció egyetlen taxonómiára szűkíthető, ha
  több tartalomtípus külön kategóriarendszere futna össze egy sávban

Elkészült (5. fázis — kiemelt panelos dizájn):

* Új `layout="hero"` elrendezés: nagy kiemelt panel a kiválasztott számmal —
  nagy borító, cím, előadó, tekerő sáv, nagy lejátszás gomb, kedvelés és
  lejátszásszám
* A panel háttere magának a borítónak az elmosott, sötétített változata, így
  minden számnál más hangulatot kap
* A panel alatt a lista sorszámozott, tömör formában
* A panel mindig sötét üveghatású, tehát világos és sötét oldalon is
  szándékosnak látszik
* Mobilon a panel egy hasábbá rendeződik, középre igazítva
* GitHub alapú automatikus frissítés (lásd fentebb)

Elkészült (4. fázis — a látható lejátszó):

* `[playlist_player]` shortcode — Divi Szöveg vagy Kód modulba beírva működik
* Lista és rács nézet, kategória-navigáció a hierarchia megtartásával
* Ragadós lejátszósáv az oldal alján: borító, cím, tekerés, hangerő,
  előző/következő, véletlen sorrend, ismétlés
* Like gomb és lejátszásszám minden számnál
* Keresés, rendezés (legújabb, legtöbbet hallgatott, legkedveltebb, cím,
  véletlen), további számok betöltése
* MediaSession: telefonon a zárolt képernyőn is látszik a cím és a borító,
  működnek a rendszer- és Bluetooth-gombok
* Lapváltás után a lejátszó ott folytatja, ahol abbahagytad
* Billentyűzet: Space, balra/jobbra nyíl, M
* A `/wp-json/` útvonalat blokkoló szervereken automatikusan átvált a
  `?rest_route=` formára

Shortcode paraméterek:

    [playlist_player
        category="house,techno"   kategória azonosító vagy slug
        post_type="pl_track"      csak egy tartalomtípus
        layout="hero|list|grid"   kiemelt panel, lista vagy rács
        columns="3"               rács oszlopszám (1-6)
        limit="20"                számok oldalanként
        orderby="date|plays|likes|title|random|menu_order"
        order="desc|asc"
        nav="yes|no"              kategória-navigáció
        nav_limit="12"            ennyi kategória látszik, 0 = mind
        nav_taxonomy="pl_category"  csak egy taxonómia kategóriái
        search="yes|no"           keresőmező
        sort="yes|no"             rendezés választó
        accent="#f0a12e"          kiemelő szín ]

Elkészült (3. fázis — statisztika motor és REST API):

* **Lejátszó → Beállítások** képernyő: itt jelölöd ki, mely tartalomtípusok
  kerüljenek a lejátszóba (pl. a meglévő Podcastok is)
* Automatikus hangfájl-felismerés más tartalomtípusoknál is: hozzárendelt
  médiatár-fájl, `[audio]` shortcode, podcast enclosure, vagy csatolt hangfájl
  — átköltöztetés nélkül
* Lejátszás- és like-számlálás versenyhelyzet-biztos, atomi növeléssel
* Esemény napló (`wp_pl_events`) az időbeli kimutatásokhoz
* Vendég-azonosítás véletlen sütivel; nyers IP-cím nem kerül adatbázisba
* Egy látogató egy számot csak egyszer kedvelhet — adatbázis szintű
  UNIQUE index garantálja
* Lejátszás csak ténylegesen lehallgatott idő után számol, látogatónként
  beállítható türelmi idővel
* REST API: `/wp-json/plplayer/v1/tracks`, `/categories`, `/counters`,
  `/tracks/{id}/play`, `/tracks/{id}/like`
* A számlálók külön végponton töltődnek, így page cache mellett sem
  fagynak be

Elkészült (2. fázis — tömeges import):

* **Lejátszó → Tömeges import** képernyő
* Több hangfájl kijelölése a Médiatárból, vagy feltöltés ugyanabban az ablakban
* Táblázatos előnézet a beolvasott ID3 adatokkal, mentés előtt szerkeszthetően
* Kategóriák, címkék és állapot (közzétett / vázlat) egy lépésben az egész
  kötegre
* Beágyazott borítókép importálása borítóként, azonos borítóknál a már
  feltöltött kép újrahasznosításával
* Duplikátum-védelem: egy hangfájlhoz csak egy zeneszám tartozhat
* Fájlonkénti importálás folyamatjelzővel, így nagy köteg sem futhat
  időtúllépésbe

Elkészült (1. fázis — alapok):

* Bővítmény váz, aktiválás, adatbázis séma verziókezeléssel
* `pl_track` poszttípus (Zeneszámok)
* `pl_category` hierarchikus kategória-taxonómia (mappa a mappában)
* `pl_tag` szabad címke-taxonómia
* Zeneszám adatlap: hangforrás (Médiatár vagy külső CDN URL), előadó, album,
  év, hossz
* ID3 automatikus kitöltés a Médiatárból választott fájlból (előadó, album,
  év, hossz, cím) — csak az üres mezőkbe ír
* Zeneszámok listája: borító, előadó, hossz, hangfájl állapota, lejátszás- és
  like-szám, rendezhető oszlopokkal

Következő fázisok: saját Divi modul (hogy shortcode helyett kattintva
állítható legyen), admin statisztika képernyő grafikonokkal és CSV exporttal.

== Adatkezelés ==

A bővítmény törlésekor alapértelmezésben **minden adat megmarad**. A zenék, a
kategóriák és a statisztika csak akkor törlődik, ha a `plp_settings` beállításban
a `delete_data_on_uninstall` értéke be van kapcsolva.
