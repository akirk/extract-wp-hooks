<?php
class Ability_Schema_Helpers {
	public static function register() {
		wp_register_ability( 'my-apps/add-app', array(
			'input_schema' => array( 'type' => 'object', 'required' => array( 'name', 'url' ), 'properties' => array_merge( array( 'name' => array( 'type' => 'string' ) ), self::properties( __( 'App URL.', 'my-apps' ) ) ) ),
			'output_schema' => self::output_schema(),
			'meta' => array( 'annotations' => array( 'readonly' => false ), 'show_in_rest' => true ),
		) );
	}
	private static function properties( $description ) {
		return array( 'url' => array( 'type' => 'string', 'description' => $description ) );
	}
	private static function output_schema() {
		return array( 'type' => 'object', 'properties' => self::properties( 'Returned URL.' ) );
	}
}
