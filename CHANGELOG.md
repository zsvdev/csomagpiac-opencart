# Változások

## 1.1.0 – 2026-12-04

- Frissítésjelzés: a bővítmény 12 óránként megnézi a GitHubon (zsvdev/csomagpiac-opencart) a legutóbbi kiadást. Ha újabb verzió van, a beállítások és a „Csomagpiac küldemények” oldal tetején sáv jelenik meg letöltési linkkel, az admin értesítései (csengő ikon) közé pedig verziónként egy bejegyzés kerül a változások listájával. Kikapcsolható: Általános fül → Frissítések keresése; ugyanitt az „Ellenőrzés most” gomb.
- Az útmutató frissítési leírása javítva: az OpenCart 4 telepítője a már telepített bővítményt nem írja felül, ezért frissítéskor a csomag tartalmát az `extension/csomagpiac/` mappába kell másolni.

## 1.0.2 – 2026-12-04

- A csomagok saját OpenCart forrással (sourceId 9) mennek a Csomagpiacba, így a portálon „OpenCart · <bolt>” jelenik meg „WooCommerce · <bolt>” helyett. Ha a Csomagpiac rendszer még nem ismeri ezt a forrást, a bővítmény automatikusan a korábbi közös webshop forrással küldi a csomagot.

## 1.0.1 – 2026-12-04

- Javítás: az API hibaüzenet nem ismétli meg a fő üzenetben már szereplő mezőhibát (pl. „Packeta: X (packeta: X)”).
- A bővítmény szerzője: Csomagpiac.

## 1.0.0 – 2026-12-03

Első kiadás OpenCart 4-hez, a Csomagpiac for WooCommerce 2.x funkcióival.

- Szállítási módok: DPD, MPL, Foxpost (Packeta Z-BOX / Z-Pont), Pannon XP, Packeta (külföld).
- Árazás: alapár, súly- és kosárérték-sávok, ingyenes határ, súlykorlát, zóna, utánvét díja, adóosztály.
- Térképes csomagpontválasztó a pénztárban és az adminban; napi pontszinkron.
- Rendelés panel, „Csomagpiac küldemények” lista, tömeges címke / adatküldés / nyomtatás / státuszfrissítés.
- Státusz szinkron cronnal, rendelésstátusz-leképezés, követési link a rendelés előzményeiben.
- Napló, teszt mód, magyar és angol nyelv.
