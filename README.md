# Csomagpiac for OpenCart

A Csomagpiac szállítási integráció OpenCart 4 webáruházakhoz. A WooCommerce bővítmény funkcióit hozza OpenCartba:
szállítási módok és árazás, térképes csomagpontválasztó a pénztárban, egy kattintásos címke, tömeges műveletek,
küldeménykövetés és státusz szinkron.

**Felhasználói útmutató:** [docs/Csomagpiac-for-OpenCart-1.1-telepitesi-utmutato.pdf](docs/Csomagpiac-for-OpenCart-1.1-telepitesi-utmutato.pdf)

## Funkciók

- Szállítási módok: DPD és MPL házhozszállítás, DPD csomagpont, Foxpost csomagautomata / csomagpont
  (Packeta Z-BOX és Z-Pont is), MPL PostaPont, csomagautomata és postán maradó, Pannon XP nagycsomag,
  Packeta házhoz és átvevőpont külföldre.
- Árazás módonként: alapár, súly- és kosárérték-sávok („e fölött → díj”), ingyenes szállítás értékhatártól,
  maximális kosársúly, földrajzi zóna, utánvét díja (külön rendelés-összesítő sorként), adóosztály, bruttó/nettó árak.
- Térképes csomagpontválasztó (Leaflet + OpenStreetMap vagy saját csempeszolgáltató): keresés irányítószámra,
  településre, címre, saját helyzet, nyitvatartás. A pontokat a bolt naponta letölti, így a pénztár gyors és
  az API token nem kerül a böngészőbe.
- A rendelés nem adható le csomagpont nélkül (a pénztárban és szerveroldalon is ellenőrizve); a kiválasztott pont
  a rendelés szállítási módjának nevében is megjelenik (visszaigazoló e-mail, számla, vásárlói fiók).
- Packeta szabályok: célország szerinti módok, 15 kg-os korlát, utánvét csak ahol a szolgáltatás engedi.
- Admin rendelés panel: címke vagy csak adatküldés, felvételi cím, utánvét felülírása, biztosítás, több csomag,
  automatából feladás, csomagméret, Pannon XP dobozok, csomagpont módosítása térképen, státusz és követési események,
  törlés.
- „Csomagpiac küldemények” lista (Értékesítés menü): szűrés, tömeges címke / adatküldés folyamatjelzővel,
  összevont nyomtatás (A6 vagy 4 címke A4-en), státuszfrissítés.
- Automatikus státusz szinkron OpenCart cronnal, rendelésstátusz-leképezés, követési link a rendelés előzményeiben
  (e-mail értesítéssel).
- Napló az adminban (letölthető), teszt mód a Csomagpiac demó rendszeréhez, magyar és angol felület.
- Frissítésjelzés: 12 óránként megnézi a GitHub legutóbbi kiadását; új verziónál sáv a beállításoknál és a
  küldeménylistán, valamint bejegyzés az admin értesítései (csengő) között.

## Követelmények

- OpenCart 4.0.2.0 vagy újabb (tesztelve: 4.1.0.4)
- PHP 8.0 vagy újabb (tesztelve: 8.3), `curl`, `json`, `mbstring`
- Csomagpiac ügyfélfiók és API token
- A pontok és a státuszok automatikus frissítéséhez beállított OpenCart cron

## Telepítés röviden

1. `php tools/build.php` → `dist/csomagpiac.ocmod.zip` (vagy töltsd le a kiadásból).
2. Admin: **Bővítmények → Telepítő** → feltöltés, majd a sorban **Telepítés**.
3. **Bővítmények → Bővítmények → Szállítás** → Csomagpiac → **Telepítés**, majd **Szerkesztés**.
4. API token, teszt mód, **Kapcsolat ellenőrzése**, csomagpontok letöltése, szállítási módok árazása.

## Frissítés

Az OpenCart 4 telepítője a már telepített bővítményt nem írja felül, ezért a kiadásból letöltött
`csomagpiac.ocmod.zip` tartalmát a bolt `extension/csomagpiac/` mappájába kell másolni (felülírva), majd
üríteni a sablon gyorsítótárat. A szállítási bővítményt ne távolítsd el: az törli a beállításait.

Új kiadás: `gh release create vX.Y.Z dist/csomagpiac.ocmod.zip docs/…pdf` – a boltok a `tag_name`
(`vX.Y.Z`) és a `csomagpiac.ocmod.zip` csatolmány alapján jelzik az új verziót, ezért ezek neve nem változhat.

A részletes leírás a PDF útmutatóban van.

## Fejlesztés

```
src/                    a telepítőcsomag tartalma (install.json + admin, catalog, system)
  admin/                beállítások, rendelés panel, küldemény lista, utánvét összesítő
  catalog/              szállítási mód, pénztár események, csomagpont végpontok, cron
  system/library/       közös könyvtár (API kliens, szállítók, küldemények, pontok, címkék)
tests/run.php           függőség nélküli egységtesztek (php tests/run.php)
tools/build.php         telepítőcsomag készítése a dist/ mappába
tools/extract-strings.php  a könyvtár magyar fordításainak ellenőrzése
tools/render-guide.js   az útmutató PDF-je a docs/guide.html-ből (Chrome + pdftotext)
docs/                   felhasználói útmutató (HTML forrás, képek, PDF)
```

Verzióemeléskor az `src/install.json` és a `src/system/library/csomagpiac.php` (`VERSION`) értéke egyezzen –
a build ezt ellenőrzi.

## Harmadik fél kódja

- [FPDF](http://www.fpdf.org/) és [FPDI](https://www.setasign.com/fpdi) – címkék összevonása (licencük a
  `src/system/library/vendor` mappában).
- [Leaflet](https://leafletjs.com/) és Leaflet.markercluster – térkép a csomagpontválasztóban.

## Licenc

MIT – lásd a [LICENSE](LICENSE) fájlt. A mellékelt külső könyvtárak a saját licencük alatt állnak (FPDF: saját
megengedő licenc, FPDI: MIT, Leaflet: BSD-2-Clause, Leaflet.markercluster: MIT).
