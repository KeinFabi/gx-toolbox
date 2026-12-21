<?php
/* --------------------------------------------------------------
   GX-Toolbox by KeinFabi – Zusatzfunktion „PayPal3-Hinweis ausblenden“
   Gambio zeigt bei installiertem PayPal3-Modul (paypal3.php) bei jedem Admin-Aufruf den nicht ausblendbaren
   Hinweis „Dein PayPal-Modul ist veraltet“. Ist die Zusatzfunktion in der GX-Toolbox eingeschaltet, wird der
   Hinweis entfernt statt neu angelegt. Das PayPal3-Modul selbst bleibt installiert und funktioniert unverändert.
   -------------------------------------------------------------- */

class GXToolboxLegacyPayPalModuleNotice extends GXToolboxLegacyPayPalModuleNotice_parent
{
    public function sync(): void
    {
        $hide = false;
        try {
            $hide = (string)MainFactory::create('ConfigurationStorage', 'modules/KeinFabiGXToolbox')->get('hidePaypal3Notice') === '1';
        } catch (\Throwable $e) {
        }
        if (!$hide) {
            parent::sync();
            return;
        }
        if ($this->findMessage() !== null) {
            $this->service->deleteMessageByIdentifier(new StringType(self::IDENTIFIER));
        }
    }
}
