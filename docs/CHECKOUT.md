# Checkout & verzendcontrole

## Uitrollen per webshop

1. Installeer op een testwinkel. Ga naar HB UCS → Modules → Checkout & verzendcontrole. De module staat na een upgrade uit. Na inschakeling is de standaardmodus **Alleen monitoren**. Die verandert geen keuze, laadt geen klantinterface en blokkeert geen betaling.
2. Bekijk bij een testorder het verzendverloop. Een aangeboden tarief bewijst niet dat een klant het heeft aangeklikt. Activeer tijdelijk technische logging als je ook afgebroken controles wilt volgen.
3. Open HB UCS → Checkout & verzendcontrole. Controleer de winkeladressen en vink afhaaltypes of losse instanties aan. Een heel type omvat alle instanties. QLS blijft een servicepunt. Een winkelafhaalbevestiging geldt per pakket. Laat ook de controle bij één beschikbare methode aan.
4. Koppel desgewenst exact één betaald tarief aan de gratis variant met dezelfde vervoerder, zone en bezorgvorm. Zet de koppelingen aan. De beheerder controleert de betekenis van eigen tariefnamen. Bij een verdwenen betaald tarief komt uitsluitend een beschikbaar gratis doel in aanmerking. Anders opnieuw bevestigen. De omgekeerde richting geeft geen automatische toestemming.
5. Activeer alleen de checkouttypen die je gebruikt. Kies **Actief**, laat de betalingsblokkering aan en test met en zonder account. Controleer bedragen, btw, echte betaalmethoden in testmodus, kortingscodes, postcodes, losse en gebundelde artikelen, productuitsluitingen en servicepunten. Test ook meerdere pakketten, mobiel, trage verbindingen, twee tabbladen, snel wisselende adressen en mislukte betalingen. Let op express checkouts die de normale interface overslaan. Test die apart vóór productie.
6. Zet bij problemen de hoofdschakelaar uit en verwijder eventueel eerder gecachte pagina's. Geen sessies, tarieven of Redis-databases wissen. De QLS-correctie voor gratis servicepunten hoort bij de bestaande QLS-module.

## Grenzen en beheer

De klant kan een geselecteerd tarief bevestigen, ook wanneer WooCommerce het vooraf aanvinkt. De klassieke checkout herkent ook een directe klik op een tarief. Een voorselectie is op zichzelf geen afhaalakkoord. Bij wijzigingen controleert de server de actuele pakketinhoud, bestemming, valuta, tarief-ID en, indien ingeschakeld, het bedrag inclusief belasting. Het technische bewijs is sessiegebonden. Het is geen bewijs van identiteit. Alleen de provider kan een servicepunt valideren. Controleer de beschikbaarheid van een QLS-integratie vóór gebruik met Blocks.

De controle gebruikt de bestaande WooCommerce-herberekening en voegt geen tarief toe. Als een productregel bezorging verwijdert, kan de klant alleen akkoord gaan met afhalen of de winkelwagen aanpassen. Toets de productregels van Conditional Shipping apart. Nieuwe beheerorders, automatisch aangemaakte verlengingen en het betalen van bestaande bestellingen vallen buiten de reguliere checkoutcontrole.

Orderhistorie bevat de laatste 32 gebeurtenissen uit de winkelwagensessie. Die volgen de bewaartermijn van de order. De aparte technische lijst bevat maximaal 100 gebeurtenissen gedurende 1 tot 30 dagen. De lijst vervalt ook na uitschakelen van de logoptie. De module bewaart hierin geen adres, IP, e-mail, betaalgegevens, bevestigingstoken of servicepuntcode. Bij gelijktijdige verzoeken kan deze tijdelijke lijst onvolledig zijn.

## Cache

Sluit de echte winkelwagen- en checkoutpaden, WooCommerce AJAX en dynamische Store API-routes (ook via rest_route) uit van paginacache in de reverse proxy en Cloudflare. Respecteer no-store en WooCommerce-sessiecookies. De plugin kan een al bestaande CDN-hit niet tegenhouden. Controleer apart als gast en in een tweede schone sessie of namen, prijzen, keuzes en aantallen gescheiden blijven. Diagnose → Checkout controleren toont de headers van de huidige browsersessie. Gebruik een gevulde testwinkelwagen.

De afzonderlijke Rocket Loader-optie markeert scripts en hun geregistreerde afhankelijkheden op winkelwagen en checkout. De LiteSpeed-optie voor volledige uitsluiting schakelt paginaoptimalisatie alleen op die pagina’s uit. Bij scriptoptimalisatie moeten jQuery en de WooCommerce-afhankelijkheden vóór de controlescripts beschikbaar zijn. Test LiteSpeed combine, defer en delay elk apart, ook zonder eerdere muisbeweging. Schakel optimalisatie voor de twee pagina's uit als andere scripts de volgorde nog wijzigen. Herhaal deze controle bij een ander thema of een nieuwe cacheplugin.

## Automatische tests

- `php tests/checkout/policy.php`
- `php tests/qls/checkout.php`
- Met Playwright, Chromium en jQuery 3.7.1, `node tests/qls/checkout.cjs`. De browserproef simuleert WooCommerce-fragmenten en de Blocks-store. De QLS-kaart is gemockt.
- Voor de HTTP-tests is uitsluitend een wegwerpinstallatie op http://127.0.0.1:8951 toegestaan. Gebruik WordPress in local-modus met standaard permalinks, WooCommerce met de standaard Checkout Block-pagina, actieve HB UCS, alleen offline betaling en uitgeschakelde uitgaande e-mail. Deze test maakt orders aan en wijzigt instellingen.

Voer vanuit de pluginmap uit met WP-CLI gericht op de tijdelijke winkel en een actieve lokale webserver.

```bash
read -r product classic block home pickup < <(wp eval-file tests/checkout/fixture.php)
wp option update woocommerce_checkout_page_id "$classic"
python3 tests/checkout/live.py "$product" "$classic" "$block" "$home" "$pickup" classic
wp option update woocommerce_checkout_page_id "$block"
python3 tests/checkout/live.py "$product" "$classic" "$block" "$home" "$pickup" blocks
```

Verwijder de wegwerpinstallatie na afloop. Herhaal de live acceptatietest afzonderlijk met de gebruikte plugins, betaalproviders en CDN op staging.

De aanvullende WordPress-test controleert in afzonderlijke processen de hoofdschakelaar, beide modi, rechten, twee pakketten en het wijzigen van verzendregels. Gebruik op de tijdelijke installatie vanuit de geïnstalleerde pluginmap `for mode in off monitor active; do php tests/checkout/wordpress.php "$mode"; done`. De browserproef `node tests/checkout/storefront.cjs "$product" "$page" "$kind"` gebruikt de actieve pagina met de bijbehorende modus classic of blocks.
