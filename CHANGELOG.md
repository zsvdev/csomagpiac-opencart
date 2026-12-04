# Változások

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
