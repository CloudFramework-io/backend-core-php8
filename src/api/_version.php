<?php
class API extends RESTful
{
    function main() {

        $this->sendCorsHeaders('GET');

        if($this->getFormParamater('time_zone')) {
            $this->core->system->setTimeZone($this->getFormParamater('time_zone'));
            $script_tz = date_default_timezone_get();
        }
        if(!$this->error) {
            $this->setReturnData(array('_version'=>$this->core->_version));
            $this->addReturnData(array('time_zone_name'=>date_default_timezone_get()));
            $this->addReturnData(array('time_zone'=>$this->core->system->time_zone));
            $this->addReturnData(array('output_format'=>$this->core->system->format));
            // 8.5.30: the fingerprint, headers and vars parameters were removed. vars returned $_SERVER
            // (runtime tokens such as S2A_ACCESS_TOKEN and X-AppEngine-API-Ticket) to anonymous callers.
        }
    }
}
