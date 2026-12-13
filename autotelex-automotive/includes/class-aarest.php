<?php
/**
 * Autotelex Automotive REST
 *
 * @package autotelex-automotive
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'AARest' ) ) {
	/**
	 * Autotelex Automotive REST class.
	 */
	class AARest {


		/**
		 * Add REST API endpoint.
		 *
		 * @return void
		 */
		public function add_rest_api_endpoint(): void {
			register_rest_route(
				'autotelex-automotive/v1',
				'/manage',
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'manage_stock' ),
					'args'                => array(
						'actie'                    => array(
							'required'          => true,
							'type'              => 'string',
							'validate_callback' => array( $this, 'validate_actie' ),
							'sanitize_callback' => array( $this, 'sanitize_actie' ),
						),
						'voertuignr_hexon'         => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'hexon_id'         => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'kenteken'                 => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'verkoopprijs_particulier' => array(
							'required'          => false,
							'type'              => 'float',
							'validate_callback' => array( $this, 'validate_verkoopprijs_particulier' ),
							'sanitize_callback' => array( $this, 'sanitize_verkoopprijs_particulier' ),
						),
						'opmerkingen'              => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_opmerkingen' ),
						),
						'titel'                    => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => array( $this, 'sanitize_titel' ),
						),
						// This property is deprecated in favor of `isSold` (`extra06`).
						'verkocht'                 => array(
							'required'          => false,
							'type'              => 'bool',
							'validate_callback' => array( $this, 'validate_verkocht' ),
							'sanitize_callback' => 'aa_sanitize_autotelex_bool',
						),
						'extra06'                  => array(
							'required'          => false,
							'type'              => 'bool',
							'validate_callback' => array( $this, 'validate_extra06' ),
							'sanitize_callback' => 'aa_sanitize_autotelex_bool',
						),
						'gereserveerd'             => array(
							'required'          => false,
							'type'              => 'bool',
							'validate_callback' => array( $this, 'validate_gereserveerd' ),
							'sanitize_callback' => 'aa_sanitize_autotelex_bool',
						),
						'afbeeldingen'             => array(
							'required'          => false,
							'type'              => 'string',
							'sanitize_callback' => 'aa_sanitize_url_list',
						),
					),
					'permission_callback' => array( $this, 'check_permission' ),
				)
			);
		}

		/**
		 * Manage stock inventory for Automotive theme.
		 *
		 * @param WP_REST_Request $request The REST request.
		 *
		 * @return WP_REST_Response The response.
		 */
		public function manage_stock( WP_REST_Request $request ): WP_REST_Response {
			$action = $request->get_param( 'actie' );
			if ( 'add' === $action ) {
				$return_value = $this->add_listing( $request );
			} elseif ( 'change' === $action ) {
				$return_value = $this->change_listing( $request );
			} else {
				$return_value = $this->delete_listing( $request );
			}

			// Overwrite data because Autotelex expects a 1.
			if ( $return_value->get_status() === 200 ) {
				$return_value->set_data( 1 );
			}

			return rest_ensure_response( $return_value );
		}

		/**
		 * Verify permissions for the API endpoint.
		 *
		 * @return bool Whether the request has the right HTTP permissions set.
		 */
		public function check_permission(): bool {
			if ( ! isset( $_SERVER['PHP_AUTH_USER'] ) || ! isset( $_SERVER['PHP_AUTH_PW'] ) ) {
				return false;
			}

			$username = AASettings::instance()->get_settings()->get_value( 'authentication_settings_username' );
			$password = AASettings::instance()->get_settings()->get_value( 'authentication_settings_password' );
			return $username === $_SERVER['PHP_AUTH_USER'] && $password === $_SERVER['PHP_AUTH_PW'];
		}

		/**
		 * Handle the add action for the API endpoint.
		 *
		 * @param WP_REST_Request $request The REST request.
		 *
		 * @return WP_REST_Response A response object with the response.
		 */
		private function add_listing( WP_REST_Request $request ): WP_REST_Response {
			$hexon_id = $request->get_param( 'hexon_id' );
			if ( null === $hexon_id ) {
				return new WP_REST_Response(
					wp_json_encode(
						(object) array(
							'status' => 'failed',
							'reason' => 'No Hexon ID found.',
						)
					),
					400
				);
			}

			if ( $this->listing_exists( $hexon_id ) ) {
				return new WP_REST_Response(
					wp_json_encode(
						(object) array(
							'status' => 'failed',
							'reason' => 'Listing with the same Hexon ID already exists.',
						)
					),
					400
				);
			}

			// The `extra06` parameter is the `isSold` parameter. This replaces `verkocht`.
			$verkocht_value = $request->get_param( 'extra06' );
			$gereserveerd_value = $request->get_param( 'gereserveerd' );

			if ( true === $verkocht_value ) {
				// If a listing is sold, set the sold badge and don't set a price.
				$badge_to_set = AASettings::instance()->get_settings()->get_value( 'rest_sold_badge_name' );
				$price_to_set = null;
			} else if ( true === $gereserveerd_value ) {
				// If a listing is not sold, but is reserved, set the reserved badge and set a price.
				$badge_to_set = AASettings::instance()->get_settings()->get_value( 'rest_reserved_badge_name' );
				$price_to_set = $request->get_param( 'verkoopprijs_particulier' );
			} else {
				// If a listing is not sold and not reserved, set no badge and set the price.
				$badge_to_set = null;
				$price_to_set = $request->get_param( 'verkoopprijs_particulier' );
			}

			$title_to_set = $request->get_param( 'titel' );

			$post_id = wp_insert_post(
				array(
					'post_title'   => $title_to_set,
					'post_content' => $request->get_param( 'opmerkingen' ),
					'post_status'  => 'publish',
					'post_type'    => 'listings',
					'meta_input'   => array(
						'aa_unique_id'        => $request->get_param( 'hexon_id' ),
						'aa_voertuignr_hexon' => $request->get_param( 'voertuignr_hexon' ),
						'listing_options'     => serialize(
							array(
								'price' => array(
									'value'    => is_null( $price_to_set ) ? '' : $price_to_set,
									'original' => '',
								),
								'custom_badge' => is_null( $badge_to_set ) ? '' : $badge_to_set,
							)
						),
						// `car_sold` is used for setting the "SOLD" sign on listings. We don't use it (because we use a custom badge for the SOLD indication)
						// but the property should exist otherwise Automotive does not display the listing. `2` means not sold, `1` means sold.
						'car_sold' => 2,
					),
				)
			);
			if ( 0 === $post_id ) {
				return new WP_REST_Response(
					wp_json_encode(
						(object) array(
							'status' => 'failed',
							'reason' => 'Failed to create a post for listing.',
						)
					),
					400
				);
			}
			$this->update_attachment_data_for_post( get_post( $post_id ), $request->get_param( 'afbeeldingen' ) );
			return new WP_REST_Response(
				wp_json_encode(
					(object) array(
						'status'  => 'success',
						'details' => get_permalink( $post_id ),
					)
				),
				200
			);
		}

		/**
		 * Handle the change action for the API endpoint.
		 *
		 * @param WP_REST_Request $request The REST request.
		 *
		 * @return WP_REST_Response A response object with the response.
		 */
		private function change_listing( WP_REST_Request $request ): WP_REST_Response {
			$hexon_id = $request->get_param( 'hexon_id' );
			if ( null === $hexon_id ) {
				return new WP_REST_Response(
					wp_json_encode(
						(object) array(
							'status' => 'failed',
							'reason' => 'No Hexon ID found.',
						)
					),
					400
				);
			}

			// NEW method, use hexon_id.
			$post = $this->get_listing_by_meta_id( $hexon_id );
			if ( is_null( $post ) ) {
				// OLD (fallback) method, use voertuignr_hexon.
				$post = $this->get_listing_by_meta_id( $request->get_param( 'voertuignr_hexon' ) );

				if ( is_null( $post ) ) {
					return new WP_REST_Response(
						wp_json_encode(
							(object) array(
								'status' => 'failed',
								'reason' => 'The post with that Hexon ID does not exist.',
							)
						),
						200
					);
				}

				// If we find a post with the old identifier, we should update the identifier.
				update_post_meta( $post->ID, 'aa_unique_id', $request->get_param( 'hexon_id' ) );
			}

			// To be sure, update the voertuignr_hexon ID.
			update_post_meta( $post->ID, 'aa_voertuignr_hexon', $request->get_param( 'voertuignr_hexon' ) );

			$listing_options = unserialize( get_post_meta( $post->ID, 'listing_options', true ) );

			// The `extra06` parameter is the `isSold` parameter. This replaces `verkocht`.
			$verkocht_value = $request->get_param( 'extra06' );
			$gereserveerd_value = $request->get_param( 'gereserveerd' );

			if ( true === $verkocht_value ) {
				// If a listing is sold, set the sold badge and don't set a price.
				$badge_to_set = AASettings::instance()->get_settings()->get_value( 'rest_sold_badge_name' );
				$price_to_set = null;
			} else if ( true === $gereserveerd_value ) {
				// If a listing is not sold, but is reserved, set the reserved badge and set a price.
				$badge_to_set = AASettings::instance()->get_settings()->get_value( 'rest_reserved_badge_name' );
				$price_to_set = $request->get_param( 'verkoopprijs_particulier' );
			} else {
				// If a listing is not sold and not reserved, set no badge and set the price.
				$badge_to_set = null;
				$price_to_set = $request->get_param( 'verkoopprijs_particulier' );
			}

			$listing_options['custom_badge'] = is_null( $badge_to_set ) ? '' : $badge_to_set;
			$listing_options['price'] = array(
				'value'    => is_null( $price_to_set ) ? '' : $price_to_set,
				'original' => '',
			);

			$title_to_set = $request->get_param( 'titel' );

			$new_post_data = array(
				'post_title'   => $title_to_set,
				'post_content' => $request->get_param( 'opmerkingen' ),
			);

			$new_meta_data = array(
				'listing_options' => serialize( $listing_options ),
				// `car_sold` is used for setting the "SOLD" sign on listings. We don't use it (because we use a custom badge for the SOLD indication)
				// but the property should exist otherwise Automotive does not display the listing. `2` means not sold, `1` means sold.
				'car_sold' => 2,
			);

			$new_post_data = array_filter(
				$new_post_data,
				function ( $element ) {
					return ! is_null( $element );
				}
			);

			$new_meta_data = array_filter(
				$new_meta_data,
				function ( $element ) {
					return ! is_null( $element );
				}
			);

			$new_post_data['meta_input'] = $new_meta_data;
			$new_post_data['ID']         = $post->ID;

			wp_update_post(
				$new_post_data
			);

			$this->update_attachment_data_for_post( $post, $request->get_param( 'afbeeldingen' ) );
			return new WP_REST_Response(
				wp_json_encode(
					(object) array(
						'status'  => 'success',
						'details' => get_permalink( $post->ID ),
					)
				),
				200
			);
		}

		/**
		 * Update the attachment meta data for posts.
		 *
		 * @param WP_Post $post The post to add the attachments to.
		 * @param array   $attachment_urls The URLs of the attachments to add.
		 *
		 * @return void
		 */
		private function update_attachment_data_for_post( WP_Post $post, array $attachment_urls ): void {
			$attachments_to_add = array();
			foreach ( $attachment_urls as $attachment_url ) {
				$attachment_id = aa_get_attachment_by_url( $attachment_url );
				if ( null === $attachment_id ) {
					$attachment_id = aa_generate_attachment_from_url( $attachment_url );
				}
				if ( null !== $attachment_id ) {
					$attachments_to_add[] = $attachment_id;
				}
			}

			update_post_meta( $post->ID, 'gallery_images', $attachments_to_add );
		}

		/**
		 * Handle the delete action for the API endpoint.
		 *
		 * @param WP_REST_Request $request The REST request.
		 *
		 * @return WP_REST_Response A response object with the response.
		 */
		private function delete_listing( WP_REST_Request $request ): WP_REST_Response {
			// We don't have the hexon_id when deleting, so we use the voertuignr_hexon.
			$post = $this->get_listing_by_voertuignr_hexon( $request->get_param( 'voertuignr_hexon' ) );
			if ( is_null( $post ) ) {
				return new WP_REST_Response(
					wp_json_encode(
						(object) array(
							'status' => 'failed',
							'reason' => 'The post with that Voertuignr Hexon ID does not exist.',
						)
					),
					200
				);
			}

			$should_delete_listings = AASettings::instance()->get_settings()->get_value( 'rest_remove_listings_on_delete_call' );
			if ( $should_delete_listings ) {
				$deleted_post = wp_delete_post( $post->ID, true );
				if ( false === $deleted_post || null === $deleted_post ) {
					return new WP_REST_Response(
						wp_json_encode(
							(object) array(
								'status' => 'failed',
								'reason' => 'The post could not be deleted.',
							)
						),
						400
					);
				}

				return new WP_REST_Response(
					wp_json_encode(
						(object) array(
							'status' => 'success',
							'reason' => 'Listing successfully deleted.',
						)
					),
					200
				);
			} else {
				$listing_options = unserialize( get_post_meta( $post->ID, 'listing_options', true ) );

				// Unset price and badge.
				$listing_options['custom_badge'] = '';
				$listing_options['price'] = array(
					'value'    => '',
					'original' => '',
				);

				$new_post_data = array();

				// We prefix the title if the listing is removed and should not be deleted.
				$replace_value = AASettings::instance()->get_settings()->get_value( 'rest_text_when_listing_sold' );
				if ( '' !== $replace_value ) {
					$new_post_data['post_title'] = esc_html( $replace_value );
				}

				$new_meta_data = array(
					'listing_options' => serialize( $listing_options ),
				);

				$new_post_data = array_filter(
					$new_post_data,
					function ( $element ) {
						return ! is_null( $element );
					}
				);

				$new_meta_data = array_filter(
					$new_meta_data,
					function ( $element ) {
						return ! is_null( $element );
					}
				);

				$new_post_data['meta_input'] = $new_meta_data;
				$new_post_data['ID']         = $post->ID;

				wp_update_post(
					$new_post_data
				);

				return new WP_REST_Response(
					wp_json_encode(
						(object) array(
							'status' => 'success',
							'reason' => 'Listing was found but not deleted due to plugin settings.',
						)
					),
					200
				);
			}
		}

		/**
		 * Verify whether a listing already exists (based on the value of aa_unique_id).
		 *
		 * @param string $meta_id The meta ID value.
		 *
		 * @return bool True when the post exists already, false otherwise.
		 */
		private function listing_exists( string $meta_id ): bool {
			$posts = get_posts(
				array(
					'meta_key'   => 'aa_unique_id',
					'meta_value' => $meta_id,
					'post_type'  => 'listings',
				)
			);
			return count( $posts ) > 0;
		}

		/**
		 * Get a listing by its meta id value (of aa_unique_id).
		 *
		 * @param string $meta_id The meta ID value.
		 *
		 * @return WP_Post|null The found posts or null on failure.
		 */
		private function get_listing_by_meta_id( string $meta_id ): ?WP_Post {
			$posts = get_posts(
				array(
					'meta_key'   => 'aa_unique_id',
					'meta_value' => $meta_id,
					'post_type'  => 'listings',
				)
			);
			if ( count( $posts ) === 1 ) {
				return $posts[0];
			} else {
				return null;
			}
		}

		/**
		 * Get a listing by its meta id value (of aa_voertuignr_hexon).
		 *
		 * @param string $meta_id The meta ID value.
		 *
		 * @return WP_Post|null The found posts or null on failure.
		 */
		private function get_listing_by_voertuignr_hexon( string $meta_id ): ?WP_Post {
			$posts = get_posts(
				array(
					'meta_key'   => 'aa_voertuignr_hexon',
					'meta_value' => $meta_id,
					'post_type'  => 'listings',
				)
			);
			if ( count( $posts ) === 1 ) {
				return $posts[0];
			} else {
				return null;
			}
		}

		/**
		 * Sanitize actie REST parameter.
		 *
		 * @param mixed           $param   The value of the REST parameter.
		 * @param WP_REST_Request $request The request.
		 * @param string          $key     The key of the parameter.
		 *
		 * @return bool Whether the actie parameter was validated correctly.
		 */
		public function validate_actie( $param, WP_REST_Request $request, string $key ): bool {
			return 'add' === $param || 'change' === $param || 'delete' === $param;
		}

		/**
		 * Sanitize actie REST parameter.
		 *
		 * @param mixed           $value   The value of the REST parameter.
		 * @param WP_REST_Request $request The request.
		 * @param string          $param   The parameter name.
		 *
		 * @return string Sanitized REST parameter for actie.
		 */
		public function sanitize_actie( $value, WP_REST_Request $request, string $param ): string {
			return strtolower( (string) $value );
		}

		/**
		 * Validate verkocht REST parameter.
		 *
		 * @param mixed           $param   The value of the REST parameter.
		 * @param WP_REST_Request $request The request.
		 * @param string          $key     The key of the parameter.
		 *
		 * @return bool Whether the verkocht parameter was validated correctly.
		 */
		public function validate_verkocht( $param, WP_REST_Request $request, string $key ): bool {
			return 'j' === $param || 'n' === $param;
		}

		/**
		 * Validate extra06 REST parameter.
		 *
		 * @param mixed           $param   The value of the REST parameter.
		 * @param WP_REST_Request $request The request.
		 * @param string          $key     The key of the parameter.
		 *
		 * @return bool Whether the verkocht parameter was validated correctly.
		 */
		public function validate_extra06( $param, WP_REST_Request $request, string $key ): bool {
			return '0' === $param || '1' === $param;
		}

		/**
		 * Validate gereserveerd REST parameter.
		 *
		 * @param mixed           $param   The value of the REST parameter.
		 * @param WP_REST_Request $request The request.
		 * @param string          $key     The key of the parameter.
		 *
		 * @return bool Whether the gereserveerd parameter was validated correctly.
		 */
		public function validate_gereserveerd( $param, WP_REST_Request $request, string $key ): bool {
			return 'j' === $param || 'n' === $param;
		}

		/**
		 * Sanitize titel REST parameter.
		 *
		 * @param mixed           $value   The value of the REST parameter.
		 * @param WP_REST_Request $request The request.
		 * @param string          $param   The parameter name.
		 *
		 * @return string Sanitized REST parameter for titel.
		 */
		public function sanitize_titel( $value, WP_REST_Request $request, string $param ): string {
			return wp_strip_all_tags( sanitize_text_field( $value ) );
		}

		/**
		 * Sanitize opmerkingen REST parameter.
		 *
		 * @param mixed           $value The value of the REST parameter.
		 * @param WP_REST_Request $request The request.
		 * @param string          $param The parameter name.
		 *
		 * @return string Sanitized REST parameter for opmerkingen.
		 */
		public function sanitize_opmerkingen( $value, WP_REST_Request $request, string $param ): string {
			return strip_tags(
				$value,
				array(
					'br',
					'b',
					'strong',
					'li',
					'ul',
					'ol',
					'i',
				)
			);
		}

		/**
		 * Validate verkoopprijs_particulier REST parameter.
		 *
		 * @param mixed           $param   The value of the REST parameter.
		 * @param WP_REST_Request $request The request.
		 * @param string          $key     The parameter name.
		 *
		 * @return bool Whether the verkoopprijs_particulier parameter was validated correctly.
		 */
		public function validate_verkoopprijs_particulier( $param, WP_REST_Request $request, string $key ): bool {
			if ( ! is_array( $param ) || ! isset( $param['prijzen'] ) ) {
				return false;
			}

			// There are two options, either `prijzen` is an empty string, meaning no prices are set. Or `prijzen` is an object meaning a price is set.
			if ( is_string( $param['prijzen'] ) ) {
				// No prices are set, will be set to null in the sanitize function.
				return true;
			}

			// We are only supporting one prijs in the prijzen array for now.
			return is_array( $param['prijzen'] ) && isset( $param['prijzen']['prijs'] ) && is_array( $param['prijzen']['prijs'] ) && isset( $param['prijzen']['prijs']['bedrag'] ) && is_numeric( $param['prijzen']['prijs']['bedrag'] );
		}

		/**
		 * Sanitize verkoopprijs_particulier REST parameter.
		 *
		 * @param mixed           $value The value of the REST parameter.
		 * @param WP_REST_Request $request The request.
		 * @param string          $param The parameter name.
		 *
		 * @return string Sanitized REST parameter for verkoopprijs_particulier.
		 */
		public function sanitize_verkoopprijs_particulier( $value, WP_REST_Request $request, string $param ): ?float {
			// `prijzen` are not set.
			if ( is_string( $value['prijzen'] ) ) {
				return null;
			}

			// `prijzen` are set.
			return floatval( $value['prijzen']['prijs']['bedrag'] );
		}
	}
}
