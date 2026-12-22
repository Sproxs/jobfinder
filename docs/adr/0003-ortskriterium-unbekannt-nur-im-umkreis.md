# Ortskriterium: „unbekannt“ lässt nur innerhalb des Umkreises durch

Grundsätzlich gilt: Ein unbekannter Wert schließt eine Stelle nie aus ([ADR 0002](0002-kein-llm-vor-den-harten-filtern.md)). Für das Arbeitsmodell machen wir davon eine Ausnahme. Innerhalb des Umkreises um den Wohnort schließt „unbekannt“ weiterhin nicht aus. Außerhalb des Umkreises kommt eine Stelle nur durch, wenn ihr Arbeitsmodell ausdrücklich „remote“ ist; beim Remote-Modus „nur remote“ zählt zusätzlich „Homeoffice möglich“, weil die BA nie „remote“ liefert.

Der Grund: Die BA liefert als Arbeitsmodell nur „Homeoffice möglich“ oder „unbekannt“, und Sichten prüft jede Stelle gegen alle Suchprofile eines Jobsuchenden, also auch Stellen aus deutschlandweiten Abfragen („nur remote“, Profile ohne Wohnort). Würde „unbekannt“ auch außerhalb des Umkreises durchlassen, wäre fast jede eingesammelte Stelle ein Treffer, und der Umkreis hätte keine Wirkung.

## Considered Options

- **Grundsatz ohne Ausnahme**: „unbekannt“ lässt auch außerhalb des Umkreises durch. Abgelehnt, weil damit praktisch jede BA-Stelle zum Treffer wird.
- **Außerhalb auch „Homeoffice möglich“ für alle Remote-Modi**: Abgelehnt, weil „Homeoffice möglich“ oft hybrid bedeutet und Stellen am anderen Ende Deutschlands durchließe. Nur bei „nur remote“ ist das der beste verfügbare Hinweis.

## Consequences

- Remote-Stellen ohne Angabe zum Arbeitsmodell außerhalb des Umkreises gehen verloren. In den Sichtungen sind sie sichtbar und per „trotzdem aufnehmen“ rettbar.
- „nur remote“ lässt auch hybride Stellen mit „Homeoffice möglich“ aus ganz Deutschland durch; die Bewertung sortiert sie nach unten.
- Hat eine Stelle keinen Ort mit Koordinaten, ist die Entfernung unbekannt und die Stelle gilt als innerhalb des Umkreises, damit sie nicht verloren geht. Orte ohne Koordinaten werden deshalb nachträglich geocodiert (#245, vom PO am 21.12.2026 entschieden): BA-Orte, die die BA ohne Koordinaten liefert, beim Abruf in Deutschland, und ein täglicher Job holt alle gespeicherten Orte ohne Koordinaten nach (Konzept § 4.5). Findet Nominatim für einen Ort nichts, bleibt er ohne Koordinaten und gilt weiter als im Umkreis; das ist bewusst großzügig. Arbeitnow-Orte werden beim Abruf weltweit geocodiert; scheitert das technisch, wird die Anzeige zurückgestellt statt ohne Koordinaten übernommen, damit eine Stelle im Ausland nicht als im Umkreis gilt (Konzept § 4.3, vom PO am 19.12.2026 entschieden, #231). Arbeitnow-Anzeigen ohne Ort werden nicht übernommen, außer sie sind remote (Konzept § 4.3, vom PO am 18.12.2026 entschieden, #230).
- Ohne Wohnort gibt es keinen Umkreis: Die Abfragen gehen deutschlandweit, und das Ortskriterium entfällt.
