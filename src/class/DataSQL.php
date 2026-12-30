<?php

/**
 * Class DataSQL
 * [$sql = $this->core->loadClass('DataSQL');] Class to Handle SQL databases with CloudFramework models
 *
 * This class facilitates SQL operations aligned with a defined schema. It includes mechanisms
 * for defining and using schema mappings, resetting query settings, and generating SQL statements.
 */
class DataSQL
{
    var $version = '202512041';
    /** @var Core7  */
    var $core;
    var $error = false;
    var $errorMsg = '';
    var $entity_schema = null;
    var $entity_name = null;
    var $keys = [];
    var $fields = [];
    var $mapping = [];
    private $use_mapping = false;
    var $limit = 0;
    var $page = 0;
    var $offset = 0;
    var $order = '';
    var $debug = false;
    var $dbConnections = [];
    var $dbCredentials = [];
    var $default_time_zone_to_read = 'UTC';
    var $default_time_zone_to_write = 'UTC';
    private $joins = [];
    private $queryFields = '';
    private $queryWhere = [];
    /** Un builder de ESTA operacion fallo. Distinto de $error, que puede venir heredado. */
    private $build_error = false;
    /** @var array warnings of core.sql.strict already sent in this request */
    private static $strict_logged = [];
    private $extraWhere = '';
    private $virtualFields = [];
    private $groupBy = '';
    private $view = null;

    /**
     * DataSQL constructor.
     * @param Core7 $core
     * @param array $params where [0] is the table name and [1] is the model ['model'=>[],'mapping'=>[], etc..], 2 optionally is the connection name to have more than one connection
     */
    function __construct(Core7 &$core, array $params)
    {

        //region SET $this->core = core
        $this->core = $core;
        //endregion

        //region SET $this->debug = true; by default when we are developing in localhost
        if($this->core->is->development()) {
            $this->debug = true;
        }
        //endregion

        //region CHECK $params has the right structure
        if(!isset($params[0]) || !isset($params[1]['model']))
            return($this->addError('Missing $params with the folling structure: [{table_name},[{model=>[]}]]'));
        //endregion

        //region SET $this->entity_name
        $this->entity_name = $params[0];
        if(!is_string($this->entity_name) || !strlen($this->entity_name)) return($this->addError('Missing schema name '));
        //endregion

        //region SET $this->entity_schema and verify that exist any Key in the model
        $this->entity_schema = $params[1];
        if(!is_array($this->entity_schema)) return($this->addError('Missing schema in '.$this->entity_name));
        foreach ($this->entity_schema['model'] as $field =>$item) {
            if(stripos($item[1],'isKey')!==false) {
                $this->keys[] = [$field,(stripos($item[0],'int')!== false
                    || stripos($item[0],'bit')!== false
                    || stripos($item[0],'float')!== false
                    || stripos($item[0],'double')!== false
                    || stripos($item[0],'decimal')!== false
                    || stripos($item[0],'number')!== false)?'int':'char'];
            }

            // Detect numbers
            $this->fields[$field] = (stripos($item[0],'int')!== false
                || stripos($item[0],'bit')!== false
                || stripos($item[0],'float')!== false
                || stripos($item[0],'double')!== false
                || stripos($item[0],'number')!== false
                || stripos($item[0],'decimal')!== false
            )?'int':'char';
        }
        if(!count($this->keys)) return($this->addError('Missing Keys in the schema: '.$this->entity_name));
        //endregion

        //region SET Default TimeZone from Core
        $this->default_time_zone_to_read = $this->core->system->time_zone[0];
        //endregion

    }

    /**
     * Reset init values
     */
    public function reset() {

        $this->use_mapping = false;
        $this->limit = 0;
        $this->page = 0;
        $this->offset = 0;
        $this->order = '';
        $this->joins = [];
        $this->queryFields = '';
        $this->queryWhere = [];
        $this->virtualFields = [];
        $this->groupBy = '';
        $this->view = null;
        $this->error = false;
        $this->errorMsg = '';
        $this->build_error = false;
    }

    /**
     * Return the fields defined for the table in the schema
     * @return array|null
     */
    function getFields() {
        return array_keys($this->fields);
    }

    /**
     * Return the mapped field namesdefined in the schema mapping
     * @return array
     */
    function getMappingFields() {
        return array_values($this->mapping);
    }

    /**
     * Generates a SQL SELECT clause based on the specified fields, entity name, and optional mappings.
     *
     * @param array|null $fields An array of field names to include in the SELECT clause.
     *                            If null or empty, the fields are retrieved using entity's configuration.
     * @return string A comma-separated list of SQL SELECT fields, which may include mapped fields,
     *                JSON fields with specific casting, or fields using distinct transformations.
     */
    function getSQLSelectFields(?array $fields=null) {

        //region INIT $ret AND VERIFY $fields and IF $fields is NULL SET $fields with local fields o mapping
        $ret='';
        if(null === $fields || empty($fields)) {
            if($this->use_mapping)
                $fields = $this->getMappingFields();
            else
                $fields = $this->getFields();
        }
        //endregion

        //region IF !$this->mapping UPDATE $ret with $fields to adding the prefix table $this->entity_name.
        if(!$this->use_mapping || !count($this->mapping)) {


            //control how many ( opens there is in fields
            $opens = 0;

            foreach ($fields as $i=>$field) {

                //add separator in $ret if there is previous content
                if($ret) $ret.=',';
                //region IF $field is not included in opens and exists as field
                if(isset($this->entity_schema['model'][$field][0])) {
                    //JSON workaround https://bugs.php.net/bug.php?id=70384
                    if($this->entity_schema['model'][$field][0]=='json') {
                        $ret.='CAST('.$this->entity_name.'.'.$field.' as CHAR) as '.$field;
                    } else {
                        $ret.=$this->entity_name.'.'.$field;
                    }
                } else {
                    $ret.=DataSQL::addTableContextToSQLFields($field,array_keys($this->entity_schema['model']),$this->entity_name);
                }
                //endregion

            }
            //$this->entity_name.'.'.implode(','.$this->entity_name.'.',$fields);
        }
        //endregion
        //region ELSE UPDATE $ret APPLYING mapping
        else {
            foreach ($this->mapping as $field=>$fieldMapped) {
                if(null != $fields && !in_array($fieldMapped,$fields)) continue;

                if($this->view && (!isset($this->entity_schema['mapping'][$fieldMapped]['views']) || !in_array($this->view,$this->entity_schema['mapping'][$fieldMapped]['views']))) continue;
                if($ret) $ret.=',';
                $ret .= "{$this->entity_name}.{$field} AS {$fieldMapped}";
            }
        }
        //endregion

        //region RETURN $ret
        return $ret;
        //endregion

    }

    /**
     * Return one record based on a key
     * @param string|int $key it can ba an string or number
     * @param string $fields if null $fields = $this->getFields()
     */
    function fetchOneByKey($key, string $fields='') {
        if(is_array($key) || !$key) return [];
        $ret = $this->fetchByKeys([$key],$fields);
        if($ret) $ret= $ret[0];
        return $ret;
    }

    /**
     * Return the tuplas with the $keyWhere including $fields
     * @param $keysWhere
     * @param string $fields if null $fields = $this->getFields()
     */
    function fetchByKeys($keysWhere, $fields='') {
        // El error describe la operacion EN CURSO, no la vida del handler. CFOs::db() devuelve
        // la MISMA instancia por tabla durante toda la request, asi que heredar el error de una
        // llamada ajena dejaba MUDA la tabla entera: se devolvia sin consultar y el siguiente
        // consumidor reportaba un fallo que no habia causado.
        //
        // No se pierde nada al limpiar: addError() ya acumulo el mensaje en $this->errorMsg y lo
        // registro en $this->core->errors, que es de Core y sobrevive a esta limpieza.
        //
        // Solo aqui y en fetch()/fetchByKeys(). Los guards de :421 y :473 comprueban un error que
        // el propio metodo acaba de causar en getQuerySQLWhereAndParams() y ahi rendirse es
        // correcto: sin ellos se ejecutaria la consulta con el where malformado.
        // Actividad 4965672979529728, checks 02 y 03.
        // Si un BUILDER de esta operacion fallo, la consulta que se iba a construir esta mal:
        // abortar como siempre, SIN limpiar, para que el llamador vea su error. Es el caso de
        // setQueryWhere([]) — retorna antes de asignar queryWhere, asi que seguir adelante
        // ejecutaria un SELECT sin WHERE y devolveria la tabla entera.
        if($this->build_error) { $this->build_error = false; return ; }
        $this->error = false; $this->errorMsg = '';

        // Keys to find
        if(!is_array($keysWhere)) $keysWhere = [$keysWhere];

        // Where condition for the SELECT
        $where = ''; $params = [];
        foreach ($this->keys as $i=>$key) {

            if($where) $where.=' AND ';
            $where.=" {$this->entity_name}.{$key[0]} IN ( ";
            $values = '';
            foreach ($keysWhere as $keyWhere) {
                if(!is_array($keyWhere)) $keyWhere = [$keyWhere];
                if($values) $values.=', ';
                if($key[1]=='int') {
                    // a numeric key requires a number. Task 5554145365065728
                    if(!$this->isSqlNumber($keyWhere[$i]??null)) return $this->addError($key[0].' requires a numeric value');
                    $values.='%s';
                }
                else $values.="'%s'";
                $params[] = $keyWhere[$i];
            }

            $where.= "{$values} )";
        }

        // Fields to returned
        $sqlFields = $this->getQuerySQLFields($fields);
        $from = $this->getQuerySQLFroms();

        // Query
        $SQL = "SELECT {$sqlFields} FROM {$from} WHERE {$where}";
        if(!$sqlFields) return($this->addError('No fields to select found: '.json_encode($fields)));

        $ret = $this->core->model->dbQuery($this->entity_name.' fetch by querys: '.json_encode($keysWhere),$SQL,$params,$this->entity_schema['model']);
        if($this->core->model->error) $this->addError($this->core->model->errorMsg);
        //region EVALUATE to change datetime & timestamp to read timezone
        if($ret && $this->default_time_zone_to_write!=$this->default_time_zone_to_read)
            foreach ($ret as $i=>$item)
                $this->convertDateFieldsReadValuesIntoTimeZoneValues($ret[$i]);
        //endregion

        return $ret;
    }

    /**
     * Set a limit in the select query or fetch method.
     * @param int $limit
     */
    function setLimit($limit) {
        $this->limit = intval($limit);
    }

    /**
     * Set a page in the select query or fetch method.
     * @param int $page
     */
    function setPage($page) {
        $this->page = intval($page);
    }


    /**
     * Set a offset in the select query or fetch method.
     * @param int $offset
     */
    function setOffset($offset) {
        $this->offset = intval($offset);
    }

    /**
     * Defines the fields to return in a query. If empty it will return all of them
     * @param $fields
     */
    function setQueryFields($fields) {
        $this->queryFields = $fields;
    }

    /**
     * Array with key=>value
     * Especial values:
     *              '__null__'
     *              '__notnull__'
     *              '__empty__'
     *              '__notempty__'
     * @param Array $keysWhere
     */
    function setQueryWhere($keysWhere) {
        if(empty($keysWhere) ) return($this->addBuildError('setQueryWhere($keysWhere) $keyWhere can not be empty'));
        $this->queryWhere = $keysWhere;
    }


    /**
     * Array with key=>value
     * Especial values:
     *              '__null__'
     *              '__notnull__'
     *              '__empty__'
     *              '__notempty__'
     * @param Array $keysWhere
     */
    function addQueryWhere($keysWhere) {
        if(empty($keysWhere) ) return($this->addBuildError('setQueryWhere($keysWhere) $keyWhere can not be empty'));
        if(!is_array($keysWhere)) return($this->addBuildError('setQueryWhere($keysWhere) $keyWhere is not an array'));
        $this->queryWhere = array_merge($this->queryWhere ,$keysWhere);
    }

    // Allows to add an extra where to be added in all calls
    function setExtraWhere($extraWhere) {
        $this->extraWhere = $extraWhere;
    }

    function getExtraWhere() {
        return($this->extraWhere);
    }

    /**
     * Return [record_structure]
     * @param array $keysWhere
     * @param null $fields
     * @return array|void
     */
    function fetchOne($keysWhere=[], $fields=null, $params=[]) {
        // El limit es estado de INSTANCIA, y $cfos->db('X') devuelve SIEMPRE la misma
        // instancia por tabla durante la request. Sin restaurarlo, el siguiente fetch() sobre
        // esa tabla heredaba el LIMIT 1 y devolvia una sola fila: sintoma reproducido en el CFI
        // de HRMS applicants, donde un desplegable de 19 opciones se quedaba en 1.
        //
        // Se restaura tambien $offset porque fetch() lo recalcula como $limit*$page (:509): con
        // el limit forzado a 1, un consumidor que tuviera page fijado veia su offset corrompido.
        //
        // finally, no restore al final del cuerpo: garantiza el restore aunque fetch() lance.
        $prev_limit  = $this->limit;
        $prev_offset = $this->offset;
        $this->limit = 1;
        try {
            $ret = $this->fetch($keysWhere, $fields, $params);
            if($ret) $ret=$ret[0];
            return($ret);
        } finally {
            $this->limit  = $prev_limit;
            $this->offset = $prev_offset;
        }
    }


    /**
     * Return count
     * @param string $fields_count optional params apply a count over it. '*' by default
     * @param array|string $keysWhere where condition can be a string or array [key=>value, key=>value]
     * @param array $params optional params to apply query substitutions if $keysWhere is string
     * @return int|null
     */
    function count(string $fields_count='*', array|string $keysWhere=[],  $params=[])
    {
        if(!$fields_count) $fields_count='*';
        return $this->aggregateFunction('COUNT',$fields_count,$keysWhere,$params);
    }

    /**
     * Return sum
     * @param string $field field apply a sum
     * @param array|string $keysWhere where condition can be a string or array [key=>value, key=>value]
     * @param array $params optional params to apply query substitutions if $keysWhere is string
     * @return int|null
     */
    function sum(string $field,array|string $keysWhere=[],  $params=[])
    {
        if(!$field) return $this->addError('Missing value for $field');
        return $this->aggregateFunction('SUM',$field,$keysWhere,$params);
    }

    /**
     * Return sum
     * @param string $field field apply an avg
     * @param array|string $keysWhere where condition can be a string or array [key=>value, key=>value]
     * @param array $params optional params to apply query substitutions if $keysWhere is string
     * @return int|null
     */
    function avg(string $field='', array|string $keysWhere=[],  $params=[])
    {
        if(!$field) return $this->addError('Missing value for $field');
        return $this->aggregateFunction('AVG',$field,$keysWhere,$params);

    }

    /**
     * APPLY a query with $operator
     * @param string $function it has to be SUM, COUNT, AVG,..: https://dev.mysql.com/doc/refman/8.0/en/aggregate-functions.html
     * @param array|string $keysWhere
     * @param string $field_operator
     * @param $params
     * @return false|mixed|void|null
     */
    public function aggregateFunction(string $function, string $field_operator, array|string $keysWhere=[],  $params=[]) {
        if ($this->error) return false;

        if(!in_array(strtoupper($function),['COUNT','AVG','SUM','BIT_AND','BIT_OR','BIT_XOR','GROUP_CONCAT','JSON_ARRAYAGG','JSON_OBJECTAGG','MAX','MIN','STD','STDDEV','STDDEV_POP','STDDEV_SAMP','VAR_POP','VAR_SAMP','VARIANCE']))
            return $this->addError('Wrong aggregate function: '.$function);

        //region SET $where
        // Array with key=>value or empty
        if(is_array($keysWhere) ) {
            list($where, $_params) = $this->getQuerySQLWhereAndParams($keysWhere);
            if($this->error) return;
            $params = array_merge($params,$_params);
        }

        // String
        elseif(is_string($keysWhere) && !empty($keysWhere)) {
            $where =$keysWhere;
        } else {
            return($this->addError('fetch($keysWhere,$fields=null) $keyWhere has a wrong value'));
        }
        //endregion

        //region SET $SQL with $where && $sqlFields
        $from = $this->getQuerySQLFroms();
        $SQL = "SELECT {$function}({$field_operator}) as total FROM {$from}";

        // add extraWhere to all calls
        if($this->extraWhere) {
            if($where) $where.=" AND ".$this->extraWhere;
            else  $where=$this->extraWhere;
        }

        // add SQL where condition
        if($where) {
            $SQL.=" WHERE {$where}";
        }

        //region READ $ret with $SQL
        $ret= $this->core->model->dbQuery($this->entity_name.' fetch by querys: '.json_encode($keysWhere),$SQL,$params,$this->entity_schema['model']);
        if($this->core->model->error) $this->addError($this->core->model->errorMsg);
        //endregion

        //region RETURN total or null if error
        return($ret[0]['total']??null);
        //endregion
    }

    /**
     * Return records [0..n][record_structure] from the db object
     * @param array|string $keysWhere where condition can be a string or array [key=>value, key=>value]
     * @param null|string $fields fields to be returned. By default $this->queryFields
     * @param array $params optional params to apply query substitutions if $keysWhere is string
     * @return array|false
     */
    function fetch($keysWhere=[], $fields=null, $params=[]) {

        // El error describe la operacion EN CURSO, no la vida del handler. CFOs::db() devuelve
        // la MISMA instancia por tabla durante toda la request, asi que heredar el error de una
        // llamada ajena dejaba MUDA la tabla entera: se devolvia sin consultar y el siguiente
        // consumidor reportaba un fallo que no habia causado.
        //
        // No se pierde nada al limpiar: addError() ya acumulo el mensaje en $this->errorMsg y lo
        // registro en $this->core->errors, que es de Core y sobrevive a esta limpieza.
        //
        // Solo aqui y en fetch()/fetchByKeys(). Los guards de :421 y :473 comprueban un error que
        // el propio metodo acaba de causar en getQuerySQLWhereAndParams() y ahi rendirse es
        // correcto: sin ellos se ejecutaria la consulta con el where malformado.
        // Actividad 4965672979529728, checks 02 y 03.
        // Si un BUILDER de esta operacion fallo, la consulta que se iba a construir esta mal:
        // abortar como siempre, SIN limpiar, para que el llamador vea su error. Es el caso de
        // setQueryWhere([]) — retorna antes de asignar queryWhere, asi que seguir adelante
        // ejecutaria un SELECT sin WHERE y devolveria la tabla entera.
        if($this->build_error) { $this->build_error = false; return false; }
        $this->error = false; $this->errorMsg = '';

        //region SET $where
        // Array with key=>value or empty
        if(is_array($keysWhere) ) {
            list($where, $_params) = $this->getQuerySQLWhereAndParams($keysWhere);
            if($this->error) return false;
            $params = array_merge($params,$_params);
        }

        // String
        elseif(is_string($keysWhere) && !empty($keysWhere)) {
            $where =$keysWhere;
        } else {
            return($this->addError('fetch($keysWhere,$fields=null) $keyWhere has a wrong value'));
        }
        //endregion

        //region SET $sqlFields
        $distinct = '';
        if(is_string($fields) && strpos($fields,'DISTINCT ')===0) {
            $fields = str_replace('DISTINCT ','',$fields);
            $distinct = 'DISTINCT ';
        }
        $sqlFields = $this->getQuerySQLFields($fields);

        // virtual fields
        if(is_array($this->virtualFields) && count($this->virtualFields))
            foreach ($this->virtualFields as $field=>$value) {
                $sqlFields.=",{$value} as {$field}";
            }
        //endregion

        //region SET $SQL with $where && $sqlFields
        $from = $this->getQuerySQLFroms();
        $SQL = "SELECT {$distinct}{$sqlFields} FROM {$from}";

        // add extraWhere to all calls
        if($this->extraWhere) {
            if($where) $where.=" AND ".$this->extraWhere;
            else  $where=$this->extraWhere;
        }

        // add SQL where condition
        if($where) {
            $SQL.=" WHERE {$where}";
        }

        // --- GROUP BY
        if($this->groupBy) {
            $SQL .= " GROUP BY  {$this->groupBy}";
        }

        // --- ORDER BY
        if($this->order) $SQL.= " ORDER BY {$this->order}";
        if($this->limit) {
            $SQL.= " limit {$this->limit}";
            if($this->page) {
                $this->offset = $this->limit*$this->page;
            }
            if($this->offset) {
                $SQL .= " offset {$this->offset}";
            }
        }
        if(!$sqlFields) return($this->addError('No fields to select found: '.json_encode($fields)));
        //endregion
        //region READ $ret with $SQL
        $ret= $this->core->model->dbQuery($this->entity_name.' fetch by querys: '.json_encode($keysWhere),$SQL,$params,$this->entity_schema['model']);

        if($this->core->model->error) $this->addError($this->core->model->errorMsg);
        //endregion

        //region EVALUATE to change datetime & timestamp to read timezone
        if($ret && $this->default_time_zone_to_write!=$this->default_time_zone_to_read)
            foreach ($ret as $i=>$item)
                $this->convertDateFieldsReadValuesIntoTimeZoneValues($ret[$i]);
        //endregion

        return($ret);
    }

    /**
     * Update a record in db
     * @param $data
     * @return bool|null|void
     */
    public function update(&$data) {
        if(!is_array($data) ) return($this->addError('update($data) $data has to be an array with key->value'));

        if(!$this->convertDateFieldsToWriteValuesIntoTimeZoneValues($data)) return;

        // Let's convert from Mapping into SQL fields
        if($this->use_mapping) {
            $mapdata = $data;
            $data = [];
            foreach ($mapdata as $key=>$value) {
                if(!isset($this->entity_schema['mapping'][$key]['field'])) return($this->addError('update($data) $data contains a wrong mapped key: '.$key));
                $data[$this->entity_schema['mapping'][$key]['field']] = $value;
            }
        }

        $ret= $this->core->model->dbUpdate($this->entity_name.' update record: '.$this->entity_name,$this->entity_name,$data);
        if($this->core->model->error) $this->addError($this->core->model->errorMsg);
        return($ret);

    }

    /**
     * Update a record in db
     * @param $data
     * @return bool|null|void
     */
    public function upsert($data) {
        if(!is_array($data) ) return($this->addError('upsert($data) $data has to be an array with key->value'));

        if(!$this->convertDateFieldsToWriteValuesIntoTimeZoneValues($data)) return;

        // Let's convert from Mapping into SQL fields
        if($this->use_mapping) {
            $mapdata = $data;
            $data = [];
            foreach ($mapdata as $key=>$value) {
                if(!isset($this->entity_schema['mapping'][$key]['field'])) return($this->addError('upsert($data) $data contains a wrong mapped key: '.$key));
                $data[$this->entity_schema['mapping'][$key]['field']] = $value;
            }
        }

        $ret= $this->core->model->dbUpSert($this->entity_name.' upsert record: '.$this->entity_name,$this->entity_name,$data);
        if($this->core->model->error) $this->addError($this->core->model->errorMsg);
        return($ret);

    }

    /**
     * Update a record in db
     * @param $data
     * @return bool|null|void
     */
    public function insert($data) {
        if(!is_array($data) ) return($this->addError('insert($data) $data has to be an array with key->value'));

        if(!$this->convertDateFieldsToWriteValuesIntoTimeZoneValues($data)) return;

        // Let's convert from Mapping into SQL fields
        if($this->use_mapping) {
            $mapdata = $data;
            $data = [];
            foreach ($mapdata as $key=>$value) {
                if(!isset($this->entity_schema['mapping'][$key]['field'])) return($this->addError('insert($data) $data contains a wrong mapped key: '.$key));
                $data[$this->entity_schema['mapping'][$key]['field']] = $value;
            }
        }

        try {
            $ret= $this->core->model->dbInsert($this->entity_name.' insert record: '.$this->entity_name,$this->entity_name,$data);
            if($this->core->model->error) return $this->addError($this->core->model->errorMsg);
        }catch (Exception $e) {
            return $this->addError($e->getMessage());
        }
        return($ret);

    }

    /**
     * Delete a record in db
     * @param $data
     * @return bool|null|void
     */
    public function delete($data) {
        if(!is_array($data) ) return($this->addError('delete($data) $data has to be an array with key->value'));

        // Only fields of the model. Task 5554145365065728
        if(!$this->use_mapping)
            foreach (isset($data[0])?$data:[$data] as $record)
                foreach (array_keys((array)$record) as $key)
                    if(!isset($this->fields[$key])) return($this->addError('delete($data) $data contains a wrong key: '.$key));

        // Let's convert from Mapping into SQL fields
        if($this->use_mapping) {
            $mapdata = $data;
            $data = [];
            foreach ($mapdata as $key=>$value) {
                if(!isset($this->entity_schema['mapping'][$key]['field'])) return($this->addError('delete($data) $data contains a wrong mapped key: '.$key));
                $data[$this->entity_schema['mapping'][$key]['field']] = $value;
            }
        }

        $ret= $this->core->model->dbDelete($this->entity_name.' delete record: '.$this->entity_name,$this->entity_name,$data);
        if($this->core->model->error) $this->addError($this->core->model->errorMsg);
        return($ret);

    }

    /**
     * Convert "now" values in ['date','datetime','timestamp'] into TimeZoneValue before to update or insert
     * @param $data
     * @return bool
     */
    private function convertDateFieldsToWriteValuesIntoTimeZoneValues(&$data) {
        try {
            $dt = new DateTime("now", new DateTimeZone($this->default_time_zone_to_write));
            $dt_r = new DateTime("now", new DateTimeZone($this->default_time_zone_to_read));
            $tz_r = new DateTimeZone($this->default_time_zone_to_read);
            $tz_w = new DateTimeZone($this->default_time_zone_to_write);


            foreach ($data as $key=>$datum) if($datum && in_array(($this->entity_schema['model'][$key][0]??null),['date','datetime','timestamp']) && $datum){
                if($datum=='now' || $datum=='CURRENT_TIMESTAMP') {
                    if ($this->entity_schema['model'][$key][0] == 'date')
                        $data[$key] = $dt_r->format('Y-m-d');
                    else
                        $data[$key] = $dt->format('Y-m-d H:i:s');
                } elseif($this->default_time_zone_to_read != $this->default_time_zone_to_write && in_array(($this->entity_schema['model'][$key][0]??null),['datetime','timestamp'])) {
                    $dt_w = new DateTime($datum, $tz_r);
                    $dt_w->setTimezone($tz_w);
                    $data[$key] = $dt_w->format('Y-m-d H:i:s');
                }
            }
            return true;
        } catch (Exception $e) {
            $this->addError($e->getMessage());
            return false;
        }
    }

    /**
     * Convert "now" values in ['date','datetime','timestamp'] into TimeZoneValue
     * @param $data
     */
    private function convertDateFieldsReadValuesIntoTimeZoneValues(&$data) {
        if($this->default_time_zone_to_read == $this->default_time_zone_to_write) return true;

        try {
            $tz_w = new DateTimeZone($this->default_time_zone_to_write);
            $tz_r = new DateTimeZone($this->default_time_zone_to_read);
            foreach ($data as $key=>$datum) if($datum && in_array(($this->entity_schema['model'][$key][0]??null),['datetime','timestamp'])) {
                $dt = new DateTime($datum, $tz_w);
                $dt->setTimezone($tz_r);
                $data[$key] = $dt->format('Y-m-d H:i:s');
            }
            return true;
        } catch (Exception $e) {
            $this->addError($e->getMessage());
            return false;
        }
    }

    /** About Order */
    function unsetOrder() {$this->order='';}
    /**
     * Set Order into a query with a field
     * @param $field
     * @param $type
     */
    function setOrder($field, $type='ASC') {$this->unsetOrder(); $this->addOrder($field, $type);}
    /**
     * Order of the query. It REPLACES the previous order (it always did: callers share the handler).
     * Accepts rand(), field, table.field or a comma separated list, each one with optional ASC|DESC. Anything else is a
     * SQL expression: use setOrderExpression() for the ones written in the code. Task 5554145365065728
     * @param $field
     * @param $type
     */
    function addOrder($field, $type='ASC') {

        $field = trim(strval($field));
        if(strtolower($field)=='rand()') { $this->order = $field; return; }

        $item = '(?:\w+|`\w+`)(?:\.(?:\w+|`\w+`))?(?:\s+(?:ASC|DESC))?';
        if(!preg_match("/^{$item}(?:\s*,\s*{$item})*$/iD",$field)) {
            if($field==='' || preg_match('/;|--|#|\/\*|\b(select|union|into|sleep|benchmark|get_lock|load_file|extractvalue|updatexml)\b/i',$field)) {
                $this->addBuildError('order not allowed in '.$this->entity_name);
                return;
            }
            if(!$this->strictAllows('order-expression','order')) {
                $this->addBuildError('order expression not allowed in '.$this->entity_name.': use setOrderExpression()');
                return;
            }
        }
        $this->order = $field.((strtoupper(trim($type))=='DESC')?' DESC':' ASC');
    }

    /**
     * Order by a SQL expression WRITTEN IN THE CODE. Never pass it a value coming from the request. Task 5554145365065728
     * @param string $sql Ex: "(status='open') DESC, id DESC"
     */
    function setOrderExpression(string $sql) { $this->order = $sql; }

    /**
     * Whether a value is a number. Task 5554145365065728
     */
    private function isSqlNumber($value): bool
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value));
    }

    /**
     * Uses to be reviewed in the applications, governed by the config var core.sql.strict:
     * 'log' (default) lets them through and leaves a warning, 'enforce' rejects them, 'off' does nothing.
     * The warning never carries the value. Task 5554145365065728
     * @return bool true if the use can continue
     */
    private function strictAllows(string $case, string $field): bool
    {
        $mode = strtolower(strval($this->core->config->get('core.sql.strict') ?: 'log'));
        if($mode=='off') return true;
        $id = "{$case}:{$this->entity_name}.{$field}";
        if(!isset(self::$strict_logged[$id])) {
            self::$strict_logged[$id] = true;
            $from = '';
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,12) as $step)
                if(isset($step['file']) && $step['file']!=__FILE__) { $from = basename($step['file']).':'.$step['line']; break; }
            $this->core->logs->sendToSysLog("DataSQL strict [{$mode}] {$id} {$from}",'warning');
        }
        return $mode!='enforce';
    }

    /**
     * Constructs a SQL WHERE clause and its associated parameters based on the provided conditions.
     * This method handles complex filtering logic, including mapping keys to fields, handling comparators,
     * and processing specific formats like date and time zones. It also recursively evaluates joins and merges their conditions.
     *
     * @param array $keysWhere Associative array of conditions where keys represent fields and values are the matching values or arrays of values.
     *                         Special keys can include SQL syntax (e.g., "field >= ?", "(a > ?)", "field IN (?)").
     * @return array|false False if error or Returns an array with two elements:
     *               - The first element is the constructed SQL WHERE clause string.
     *               - The second element is an array of parameters to bind to the WHERE clause.
     */
    public function getQuerySQLWhereAndParams($keysWhere=[]) {
        if(!is_array($keysWhere) ) return($this->addError('getQuerySQLWhereAndParams($keysWhere) $keyWhere has to be an array with key->value'));

        // Where condition for the SELECT
        $where = ''; $params = [];

        // Custom query rewrites previous where.
        if(!count($keysWhere)) $keysWhere = $this->queryWhere;

        // Create Time zones
        $tz_r = new DateTimeZone($this->default_time_zone_to_read);
        $tz_w = new DateTimeZone($this->default_time_zone_to_write);

        // Loop the wheres
        if(is_array($keysWhere))
        foreach ($keysWhere as $key=>$value) {

            //region IF $key is a query. Ex: ['(a=>%s)'=>[5]] add it in $where and CONTINUE to next foreach
            if(strpos($key,'(')!== false || strpos($key,'%')!== false || stripos($key,' and ') || stripos($key,' or ')) {
                if($where) $where.=' AND ';
                $where.= $key;

                // Avoid params
                if($value===null) continue;

                // Verify $value is array of values
                if(!is_array($value)) $value = [$value];

                // Add new params
                $params = array_merge($params,$value);
                continue;
            }
            //endregion

            //region INIT $comp and EVALUATE to add in $where.=' AND'
            $comp = '=';  // default comparator;
            if($where) $where.=' AND ';
            //endregion


            //region EVALUATE if $key includes
            if (preg_match('/[=><]/', $key)) {
                if (strpos($key, '>=') === 0 || strpos($key, '<=') === 0 || strpos($key, '!=') === 0) {
                    $comp = substr($key, 0, 2);
                    $key = trim(substr($key, 2));
                } elseif (strpos($key, '>') === 0 || strpos($key, '<') === 0 || strpos($key, '<') === 0) {
                    $comp = substr($key, 0, 1);
                    $key = trim(substr($key, 1));
                }
            }
            //endregion

            // Simple where
            if($this->use_mapping) {
                if(!isset($this->entity_schema['mapping'][$key]['field'])) return($this->addError('fetch($keysWhere, $fields=null) $keyWhere contains a wrong mapped key: '.$key));
                $key = $this->entity_schema['mapping'][$key]['field'];
            } else {
                if(!isset($this->fields[$key])) return($this->addError('fetch($keysWhere, $fields=null) $keyWhere contains a wrong key: '.$key));
            }


            switch ((!is_array($value))?strval($value):'default') {
                case "__null__":
                    $where.="{$this->entity_name}.{$key} IS NULL";
                    break;
                case "__notnull__":
                    $where.="{$this->entity_name}.{$key} IS NOT NULL";
                    break;
                case "__empty__":
                    $where.="{$this->entity_name}.{$key} = ''";
                    break;
                case "__noempty__":
                    $where.="{$this->entity_name}.{$key} != ''";
                    break;
                default:

                    // null filter: it adds no condition (see core.sql.strict). '__null__' asks for IS NULL
                    if($value === null) {
                        if(!$this->strictAllows('null-filter',$key)) return $this->addError($key.' has a null filter: use __null__');
                        continue 2;
                    }

                    // IN
                    if(is_array($value)) {
                        if($this->fields[$key]=='int') {
                            // every element has to be a number, or a list of them. Task 5554145365065728
                            $numbers = [];
                            foreach ($value as $item) foreach (is_string($item)?explode(',',$item):[$item] as $number) {
                                if(is_string($number) && in_array(strtolower(trim($number)),['true','false'],true)) $number = strtolower(trim($number))=='true';
                                if(is_bool($number)) $number = intval($number);
                                if(!$this->isSqlNumber($number)) return $this->addError($key.' requires numeric values');
                                $numbers[] = $number;
                            }
                            if(!$numbers) return $this->addError($key.' has an empty list of values');
                            $where.="{$this->entity_name}.{$key} IN (%s)";
                            $params[] = implode(',',$numbers);
                        }
                        else {
                            // every element is a parameter. Task 5554145365065728
                            if(!$value) $value = [''];
                            $where.="{$this->entity_name}.{$key} IN (".implode(',',array_fill(0,count($value),"'%s'")).")";
                            foreach ($value as $item) $params[] = $item;
                        }
                    }
                    // =
                    else {
                        if($this->fields[$key]=='int') {
                            // ALLOW to change comparator with the value
                            if(strpos($value,'>=')===0) {
                                $comp='>=';
                                $value = str_replace('>=','',$value);
                            }elseif(strpos($value,'<=')===0) {
                                $comp='<=';
                                $value = str_replace('<=','',$value);
                            }elseif(strpos($value,'>')===0) {
                                $comp='>';
                                $value = str_replace('>','',$value);
                            }elseif(strpos($value,'<')===0) {
                                $comp='<';
                                $value = str_replace('<','',$value);
                            }elseif(strpos($value,'!=')===0) {
                                $comp='!=';
                                $value = str_replace('!=','',$value);
                            }

                            // a value that is not a number loses characters, or the whole condition (see core.sql.strict)
                            if(is_bool($value)) {
                                if($value===false && !$this->strictAllows('false-filter',$key)) $value = 0;
                            } elseif(!$this->isSqlNumber($value) && !$this->strictAllows('not-numeric-filter',$key))
                                return $this->addError($key.' requires a numeric value');

                            if(preg_match('/[^0-9\+\-\.]/',$value))
                                $value = preg_replace('/[^0-9\+\-\.]/','',$value);

                            if(strlen($value))
                                $where.="{$this->entity_name}.{$key} {$comp} %s";
                            else {
                                break;
                            }
                        }
                        else {
                            if(strpos($value,'%')!==false) {
                                if(strpos($value,'>=')===0) {
                                    $comp='>=';
                                    $value = str_replace('>=','',$value);
                                }elseif(strpos($value,'<=')===0) {
                                    $comp='<=';
                                    $value = str_replace('<=','',$value);
                                }elseif(strpos($value,'>')===0) {
                                    $comp='>';
                                    $value = str_replace('>','',$value);
                                }elseif(strpos($value,'<')===0) {
                                    $comp='<';
                                    $value = str_replace('<','',$value);
                                }elseif(strpos($value,'!=')===0) {
                                    $comp='!=';
                                    $value = str_replace('!=','',$value);
                                }

                                if($comp=='!=') $comp='not like';
                                else $comp='like';
                            }elseif(in_array(($this->entity_schema['model'][$key][0]??null),['date','datetime','timestamp'])) {

                                if(strpos($value,'>=')===0) {
                                    $comp='>=';
                                    $value = str_replace('>=','',$value);
                                }elseif(strpos($value,'<=')===0) {
                                    $comp='<=';
                                    $value = str_replace('<=','',$value);
                                }elseif(strpos($value,'>')===0) {
                                    $comp='>';
                                    $value = str_replace('>','',$value);
                                }elseif(strpos($value,'<')===0) {
                                    $comp='<';
                                    $value = str_replace('<','',$value);
                                }elseif(strpos($value,'!=')===0) {
                                    $comp='!=';
                                    $value = str_replace('!=','',$value);
                                }

                                if($this->default_time_zone_to_read != $this->default_time_zone_to_write) {
                                    try {
                                        $dt_w = new DateTime($value, $tz_r);
                                        if(($this->entity_schema['model'][$key][0] ?? '') == 'date')
                                            $value = $dt_w->format('Y-m-d');
                                        else {
                                            $dt_w->setTimezone($tz_w);
                                            $value = $dt_w->format('Y-m-d H:i:s');   
                                        }
                                    } catch (Exception $e) {
                                        $this->addError($e->getMessage());
                                        return false;
                                    }
                                }
                            }
                            $where.="{$this->entity_name}.{$key} {$comp} '%s'";
                        }

                        $params[] = $value;
                    }

                    break;

            }

        }

        // Search into Joins queries
        foreach ($this->joins as $_j=>$join) {
            /** @var DataSQL $object */
            $object = $join[1];
            list($joinWhere,$joinParams) = $object->getQuerySQLWhereAndParams();

            if($joinWhere) {
                // connect join conditions with AND connector
                if($where) $where.=' AND ';
                // add join where conditions replacing join table for alias
                $where.=str_replace("{$object->entity_name}.","_j{$_j}.",$joinWhere);
                // merge $joinParams to main where $params
                $params=array_merge($params,$joinParams);
            }

        }
        return [$where,$params];
    }

    /**
     * Prepares and returns the SQL fields for a query, including fields from joined entities.
     *
     * @param array|string|null $fields The fields to include in the SQL query. Can be an array or a comma-separated string.
     *                                  If null, the default query fields will be used.
     * @return string The SQL fields formatted for the query.
     */
    function getQuerySQLFields($fields=null) {

        if(!$fields) $fields=$this->queryFields;
        if($fields && is_string($fields)) $fields = DataSQL::getArrayOfSQLFieldsFromSelectString($fields);
        if(!$fields && !is_array($fields)) $fields = [];
        $ret =  $this->getSQLSelectFields($fields);
        if($ret=='*') $ret=$this->entity_name.'.*';

        foreach ($this->joins as $i=>$join) {
            /** @var DataSQL $object */
            $object = $join[1];
            $ret.=','.str_replace($object->entity_name.'.',"_j{$i}.",$object->getQuerySQLFields());
        }

        return $ret;
    }


    /**
     * Builds and returns the SQL FROM clauses for a query, including handling joins.
     *
     * This method constructs the SQL FROM statement by iterating through the defined joins and preparing
     * the necessary SQL statements to include table relationships with appropriate conditions.
     *
     * @return string The SQL FROM clause ready to be used in a full SQL query, including any necessary joins.
     */
    function getQuerySQLFroms() {
        $from = $this->entity_name;
        $table_alias = [];
        foreach ($this->joins as $i=>$join) {

            /** @var DataSQL $object */
            $object = $join[1];
            $table_alias[$object->entity_name]="_j{$i}";

            unset($join[1]);

            //by default the left join is with main table
            if(!strpos($join[2],'.'))
                $left_join = "{$this->entity_name}.{$join[2]}";
            //but if user has specify another table let's process it
            else {
                $left_join = "{$join[2]}";
                foreach ($table_alias as $source_table=>$alias) {
                    $left_join = str_replace($source_table,$alias,$left_join);
                }
            }

            $comparator = ' = ';
            $right_join = "_j{$i}.{$join[3]}";

            if(strpos($join[3],'%')!==false) $comparator = ' LIKE ';
            if(strpos($join[3],'%')!==false || strpos($join[3],'(')!==false) {
                $right_join = trim($join[3]);
                $right_join = str_replace($object->entity_name.'.',$table_alias[$object->entity_name].'.',$right_join);
            }

            //evaluate if there is a comparator element in right join
            if(strpos(trim($right_join),' ')!==false) {
                list($check_comp,$foo) = explode(' ',trim($right_join),2);
                $comparator = strtoupper($check_comp);
                if(strpos($comparator,'=')!==false
                    || strpos($comparator,'>')!==false
                    || strpos($comparator,'<')!==false
                    || strpos($comparator,'LIKE')!==false
                    || strpos($comparator,'REGEXP')!==false
                    || strpos($comparator,'NOT')!==false
                ) $comparator = ' ';
            }

            //return the from
            $from.=" {$join[0]}  JOIN {$object->entity_name} _j{$i} ON ({$left_join}{$comparator}{$right_join})";

        }

        return $from;
    }

    /**
     * Active or deactive mapping of fields
     * @param bool $use
     */
    public function useMapping($use=true) {
        $this->use_mapping = $use;
    }

    public function setView($view) {
        if(!is_string($view) && null !==$view) return($this->addBuildError('setView($view), Wrong value'));

        $this->view = $view;
    }

    /**
     * @param $type Could be inner or left
     * @param DataSQL $object
     * @param $first_field string field of the local object to join with
     * @param $join_field string field of the join object to match
     * @param $extraon string any other extra condition
     */
    function join ($type, DataSQL &$object, $first_field, $join_field,$extraon=null) {
        $this->joins[] = [$type,$object, $first_field, $join_field,$extraon];
    }

    /**
     * @param $group String The group by fields
     */
    function setGroupBy ($group) {
        $this->groupBy = $group;
    }

    /**
     * @param $field String virtual field name
     * @param $value String value or other field
     */
    function addVirtualField ($field,$value) {
        $this->virtualFields[$field] = $value;
    }

    /**
     * @param $field String virtual field name
     * @param $value String value or other field
     */
    function setVirtualField ($field,$value) {
        $this->virtualFields = [$field=>$value];
    }


    /**
     * Error de un metodo BUILDER (setQueryWhere, addOrder, setView...) de la operacion en curso.
     * Se distingue de addError() porque fetch() SI debe abortar ante el: la consulta que se iba a
     * construir esta mal. Un where que no llego a asignarse haria un SELECT sin WHERE.
     */
    function addBuildError($msg): bool
    {
        $this->build_error = true;
        return $this->addError($msg);
    }

    /**
     * Adds an error to the class error message array and to $this->core->errors object
     * @param mixed $msg The error value to be added.
     * @return bool Always returns false to facilite caller return
     */
    function addError($msg): bool
    {
        $this->error = true;
        if(!is_array($this->errorMsg)) $this->errorMsg = [$this->errorMsg];
        $this->errorMsg[] = $msg;
        $this->core->errors->add(['DataSQL'=>$msg]);
        return false;
    }

    /**
     * Return the last query executed
     * @return string|null
     */
    function getDBQuery() {
        if(!is_object($this->core->model->db)) return null;

        return($this->core->model->db->getQuery());
    }

    /**
     * Return last time spent y last query
     * @return int|null
     */
    function getDBQueryTime() {
        if(!is_object($this->core->model->db)) return null;

        return($this->core->model->db->_lastExecutionMicrotime);
    }

    /**
     * Return an array of the mapped fields ready to insert or update Validating the info
     * @param $data
     * @param array $dictionaries
     * @return array
     */
    function getValidatedArrayFromData(&$data, $all=true, &$dictionaries=[]) {

        if(!is_array($data) || !count($data)) return($this->addError('getCheckedArrayToInsert: empty or not valid data'));

        $schema_to_validate = [];
        if($this->use_mapping) {
            if(!isset($this->entity_schema['mapping']) || !count($this->entity_schema['mapping'])) return($this->addError('getCheckedArrayToInsert: There is not mapping into '.$this->entity_name));
            $schema_to_validate =  $this->entity_schema['mapping'];
        }
        else foreach ($this->entity_schema['model'] as $field=>$item) {
            list($type,$foo) = explode('|',$item[1],2);
            $schema_to_validate[$field] = ['type'=>$type,'validation'=>$item[1]];
        }

        $dataValidated = [];
        foreach ($schema_to_validate as $field=>$value) {
            if((isset($data[$field]) || $all) && isset($value['validation'])
                && !preg_match('/(^|\|)internal($|\|)/',$value['validation'])) {
                if(isset($data[$field]))
                    $dataValidated[$field] = $data[$field];
                else
                    $dataValidated[$field] = null;
            }

        }
        if(!count($dataValidated)) return($this->addError('getValidatedArrayFromData: We did not found fields to validate into the data'));

        /* @var $dv DataValidation */
        $dv = $this->core->loadClass('DataValidation');
        if(!$dv->validateModel($schema_to_validate,$dataValidated,$dictionaries,$all)) {
            $this->addError($this->entity_name.': error validating Data in Model.: {'.$dv->field.'}. '.$dv->errorMsg);
        }

        return ($dataValidated);
    }

    /**
     * Return the json form model to be used in validations in front-end
     * @return mixed|null
     */
    public function getFormModelWithMapData() {
        $fields = [];
        foreach ($this->entity_schema['model'] as $key=>$attr) {

            $type = $attr[0];
            //db: types conversions
            if(strpos($type,'int')===0) $type = "integer";
            elseif(strpos($type,'var')===0) $type = "string";
            elseif(strpos($type,'bit')===0) {
                $type = "integer";
                if(!isset($attr[1])) $attr[1] = '';
                $attr[1] = "values:0,1|".$attr[1];
            }

            $field = ['type'=> $type,'db_type'=>$attr[0]];
            $field['validation'] = (isset($attr[1]))?$attr[1]:null;
            if(strpos($field['validation'],'hidden')!==false)
                continue;
            $fields[$key] = $field;
        }
        return ($fields);
    }

    /**
     * Retrieves a simple model representation from the associated database table.
     *
     * @return mixed The simple model object fetched from the table, or false if database initialization fails.
     */
    public function getSimpleModelFromTable() {
        if(!$this->core->model->dbInit()) return false;
        return($this->core->model->db->getSimpleModelFromTable($this->entity_name));
    }

    /**
     * Splits a SQL SELECT string into an array of individual fields/expressions.
     * * This function iterates through the string character by character. It respects
     * SQL syntax context, ensuring that commas located inside parentheses (function arguments)
     * or inside quotes (string literals) are ignored during the split process.
     *
     * @param string $sql_fields The raw string of fields (e.g., "'1', Name, concat(a,b)").
     * @return string[] An array of trimmed field expressions.
     */
    public static function getArrayOfSQLFieldsFromSelectString(string $sql_fields): array
    {
        //region RETURN elements separated by ',' IF there is not spacial chars just return the elements separate by '
        if(!preg_match_all('/(?:[^,()"]|"[^"]*"|\([^\)]*\))+/i', $sql_fields, $matches))
            return explode(',',$sql_fields);
        //endregion

        //region INIT $fields,$buffer,$length,$parenDepth,$inQuote,$quoteChar
        $fields = [];
        $buffer = '';
        $length = strlen($sql_fields);

        // State tracking variables
        $parenDepth = 0;      // Tracks nested parentheses level: func(func())
        $inQuote = false;     // Are we inside a string literal?
        $quoteChar = '';      // Which quote opened the string? (' " or `)
        //endregion

        //region LOOP $sql_fields chars to feed $fields
        for ($i = 0; $i < $length; $i++) {
            $char = $sql_fields[$i];

            // 1. Handle Quotes (Single, Double, Backticks)
            // If we encounter a quote char, we toggle the state, unless we are already
            // inside a different type of quote.
            if (in_array($char, ["'", '"', '`'], true)) {
                if (!$inQuote) {
                    // Start of a quoted string/identifier
                    $inQuote = true;
                    $quoteChar = $char;
                } elseif ($char === $quoteChar) {
                    // End of the quoted string/identifier
                    // Note: Basic handling. Does not account for escaped quotes (e.g. \' )
                    // deeply, but sufficient for field splitting logic.
                    $inQuote = false;
                    $quoteChar = '';
                }
            }

            // 2. Handle Parentheses
            // We only track depth if we are NOT inside a quote/string.
            if (!$inQuote) {
                if ($char === '(') {
                    $parenDepth++;
                } elseif ($char === ')') {
                    $parenDepth--;
                }
            }

            // 3. Handle Splitting (The Comma)
            // We split ONLY if:
            // - We found a comma
            // - We are NOT inside quotes
            // - We are NOT inside parentheses (depth is 0)
            if ($char === ',' && !$inQuote && $parenDepth === 0) {
                $fields[] = trim($buffer); // Add current buffer to results
                $buffer = '';              // Reset buffer
            } else {
                $buffer .= $char;          // Build the current field string
            }
        }
        // Add the final remaining buffer if it's not empty
        if (trim($buffer) !== '') {
            $fields[] = trim($buffer);
        }
        //endregion

        //region RETURN $fields
        return $fields;
        //endregion
    }

    /**
     * Replaces specific field names in a SQL SELECT string with their table-prefixed versions.
     * * This function parses the SQL string token by token using regex to ensure safety.
     * It ignores text inside quotes (strings), existing table references (table.field),
     * and SQL aliases (AS field).
     *
     * @param string $query_fields The SELECT clause (e.g., "count(id) as total, name").
     * @param string[] $fields An array of field names belonging to the target table.
     * @param string $table The table name to prefix (e.g., "users").
     * @return string The modified SQL string.
     */
    public static function addTableContextToSQLFields(string $query_fields, array $fields, string $table): string
    {
        // Convert fields array to a map for O(1) lookup performance.
        $fieldsMap = array_flip($fields);

        /**
         * Regex Pattern Explanation:
         * 1. `'[^']*'`    : Matches single-quoted strings (SQL string literals).
         * 2. `"[^"]*"`    : Matches double-quoted strings.
         * 3. `` `[^`]*` ``: Matches backtick-quoted identifiers (to avoid breaking them).
         * 4. `\bAS\s+[\w]+`: Matches "AS alias" to prevent replacing the alias name.
         * 5. `(?<!\.)\b\w+\b`: Matches whole words (identifiers) ONLY if not preceded by a dot.
         * 6. `\*`: Matches the asterisk character (wildcard).
         * This prevents double prefixing (e.g., avoids converting "table.name" to "table.table.name").
         */
        $pattern = "/'[^']*'|\"[^\"]*\"|`[^`]*`|\bAS\s+[\w]+\b|(?<!\.)\b\w+\b|\*/i";

        return preg_replace_callback($pattern, function (array $matches) use ($fieldsMap, $table): string {
            $token = $matches[0];

            // Check if the token is a String literal, a Backticked ID, or an Alias clause.
            // If so, return it exactly as is without modification.
            if (
                str_starts_with($token, "'") ||
                str_starts_with($token, '"') ||
                str_starts_with($token, '`') ||
                stripos($token, 'AS ') === 0
            ) {
                return $token;
            }

            // Explicitly prefix the wildcard character.
            if ($token === '*') {
                return "{$table}.*";
            }

            // It is a clean identifier. Check if it exists in our target fields list.
            if (isset($fieldsMap[$token])) {
                // Return the field with the table prefix.
                return "{$table}.{$token}";
            }

            // Return the original token if it's not in the list (e.g., function names like "concat").
            return $token;

        }, $query_fields);
    }
}
