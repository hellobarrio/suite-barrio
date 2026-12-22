<?php

namespace BarrioSuite\Tests\Integration;

use BarrioSuite\Agents\Channel;
use BarrioSuite\Agents\LogStatus;
use BarrioSuite\Agents\ObjectType;
use BarrioSuite\AiUsage;
use BarrioSuite\Chatbot\SourceType;
use BarrioSuite\Columns\DateStorage;
use BarrioSuite\Columns\Format;
use BarrioSuite\Database\Db;
use BarrioSuite\Forms\Model\FormStatus;
use BarrioSuite\Forms\Model\NoteLevel;
use BarrioSuite\Seo\RedirectCode;
use WP_UnitTestCase;

// Ogni vincolo dello schema ha qui almeno una scrittura che il database deve rifiutare.
// Le righe si scrivono in SQL, senza Repository: si verifica il database da solo.
// Nel SQL {tabella} diventa il nome completo, {nome} l'id creato in set_up, {p} il prefisso.
final class SchemaTest extends WP_UnitTestCase {

	private const TABLES = [ 'forms', 'form_i18n', 'form_notifications', 'form_notifications_i18n', 'form_integrations', 'form_integrations_i18n', 'form_versions', 'form_fields', 'form_fields_i18n', 'entries', 'entry_values', 'entry_files', 'entry_notes', 'redirects', 'banners', 'banners_i18n', 'popups', 'popups_i18n', 'columns', 'agents_log', 'agents_chats', 'agents_embeddings', 'chatbot_sources', 'chatbot_chunks', 'chatbot_links', 'chatbot_conversations', 'ai_usage' ];

	/** @var array<string, int> */
	private array $id = [];

	public function set_up(): void {
		parent::set_up();
		$this->id['form']           = $this->insert( 'forms', [ 'title' => 'Contact' ] );
		$this->id['other_form']     = $this->insert( 'forms', [ 'title' => 'Other' ] );
		$this->id['notification']   = $this->settings( $this->id['form'] );
		$this->id['integration']    = $this->integration( $this->id['form'] );
		$this->id['other_integ']    = $this->integration( $this->id['other_form'] );
		$this->id['other_notif']    = $this->settings( $this->id['other_form'] );
		$this->id['version']        = $this->version( $this->id['form'], 1 );
		$this->id['unused_version'] = $this->version( $this->id['form'], 2 );
		$this->id['bare_version']   = $this->version( $this->id['form'], 3 );
		$this->id['other_version']  = $this->version( $this->id['other_form'], 1 );
		$this->id['email']          = $this->field( $this->id['version'], 'email', 0 );
		$this->id['cv']             = $this->field( $this->id['version'], 'cv', 1 );
		$this->id['unused_field']   = $this->field( $this->id['unused_version'], 'email', 0 );
		$this->field( $this->id['other_version'], 'name', 0 );

		$this->id['entry']          = $this->entry( $this->id['version'] );
		$this->id['entry_no_files'] = $this->entry( $this->id['version'] );
		$this->id['bare_entry']     = $this->entry( $this->id['bare_version'], false );
		$this->insert(
			'entry_files',
			[
				'entry_id'      => $this->id['entry'],
				'field_id'      => $this->id['cv'],
				'stored_path'   => 'a1b2c3',
				'original_name' => 'cv.pdf',
				'mime_type'     => 'application/pdf',
				'size_bytes'    => 1024,
			]
		);
		$this->id['redirect'] = $this->insert(
			'redirects',
			[
				'source' => '/old',
				'target' => '/new',
				'code'   => 301,
			]
		);
		$this->id['banner']   = $this->insert( 'banners', [ 'is_enabled' => 1 ] );
		$this->insert(
			'banners_i18n',
			[
				'banner_id' => $this->id['banner'],
				'lang'      => 'it',
				'text'      => 'Saldi',
			]
		);
		$this->id['popup'] = $this->insert(
			'popups',
			[
				'is_enabled' => 1,
				'settings'   => '{}',
			]
		);
		$this->insert(
			'popups_i18n',
			[
				'popup_id' => $this->id['popup'],
				'lang'     => 'it',
				'title'    => 'Newsletter',
			]
		);
		$this->insert(
			'columns',
			[
				'list_key'   => 'post/post',
				'column_key' => 'title',
				'position'   => 0,
			]
		);
		$this->insert(
			'columns',
			[
				'list_key'   => 'post/post',
				'column_key' => 'barrio_meta_' . md5( '_price' ),
				'position'   => 1,
				'meta_key'   => '_price',
				'format'     => 'number',
			]
		);
		$this->id['log']      = $this->insert(
			'agents_log',
			[
				'user_id'     => 1,
				'channel'     => 'mcp',
				'ability'     => 'barrio-suite/content-create',
				'status'      => 'ok',
				'object_type' => 'post',
				'object_id'   => 12,
				'summary'     => 'Draft created',
			]
		);
		$this->id['undo_log'] = $this->insert(
			'agents_log',
			[
				'user_id' => 1,
				'channel' => 'chat',
				'ability' => 'barrio-suite/seo-update-settings',
				'status'  => 'ok',
				'summary' => 'SEO settings changed',
				'revert'  => '[["PUT", "/barrio/v1/seo/settings", {"title": {"separator": "-"}}]]',
			]
		);
		$this->id['chat']     = $this->insert(
			'agents_chats',
			[
				'user_id'  => 1,
				'title'    => 'Ciao',
				'contents' => '[{"role": "user", "parts": [{"text": "Ciao"}]}]',
				'messages' => '[{"role": "user", "text": "Ciao"}]',
			]
		);
		$this->id['piece']    = $this->insert(
			'agents_embeddings',
			[
				'chat_id'   => $this->id['chat'],
				'message'   => 0,
				'start'     => 0,
				'length'    => 4,
				'model'     => 'gemini-embedding-2',
				'embedding' => 'abcd',
			]
		);
		$this->id['missing']  = $this->insert(
			'agents_embeddings',
			[
				'chat_id' => $this->id['chat'],
				'message' => 1,
				'start'   => 0,
				'length'  => 2,
			]
		);

		$this->id['post_source'] = $this->insert(
			'chatbot_sources',
			[
				'type'    => 'post',
				'post_id' => 12,
				'lang'    => 'it',
				'hash'    => md5( 'Chi siamo' ),
			]
		);
		$this->id['document']    = $this->insert(
			'chatbot_sources',
			[
				'type'  => 'file',
				'title' => 'Listino 2027',
				'file'  => md5( 'listino' ) . '.pdf',
				'page'  => 1,
			]
		);
		$this->id['text_source'] = $this->insert(
			'chatbot_sources',
			[
				'type'    => 'text',
				'lang'    => 'it',
				'title'   => 'Spedizioni',
				'content' => 'Spediamo in tutta Italia in tre giorni.',
				'context' => 'Vale dal 1° gennaio 2027, solo in Italia.',
			]
		);
		$this->id['link_source'] = $this->insert(
			'chatbot_sources',
			[
				'type'    => 'link',
				'post_id' => 14,
				'page'    => 1,
			]
		);
		$this->id['other_post']  = $this->insert(
			'chatbot_sources',
			[
				'type'    => 'post',
				'post_id' => 16,
				'lang'    => 'en',
			]
		);
		$this->id['chunk']       = $this->insert(
			'chatbot_chunks',
			[
				'source_id' => $this->id['post_source'],
				'position'  => 0,
				'text'      => 'Chi siamo',
				'model'     => 'gemini-embedding-2',
				'embedding' => 'abcd',
			]
		);
		$this->id['bare_chunk']  = $this->insert(
			'chatbot_chunks',
			[
				'source_id' => $this->id['text_source'],
				'position'  => 0,
				'text'      => 'Spediamo in tutta Italia in tre giorni.',
			]
		);
		foreach ( [ 'post_source', 'other_post' ] as $content ) {
			$this->insert(
				'chatbot_links',
				[
					'source_id' => $this->id[ $content ],
					'link_id'   => $this->id['link_source'],
				]
			);
		}
		$this->insert(
			'ai_usage',
			[
				'day'           => '2026-01-01',
				'feature'       => 'chatbot',
				'requests'      => 3,
				'unanswered'    => 1,
				'input_tokens'  => 4500,
				'output_tokens' => 300,
			]
		);
		$this->id['conversation'] = $this->insert(
			'chatbot_conversations',
			[
				'token'    => md5( 'conversation' ),
				'lang'     => 'it',
				'messages' => '[{"role": "user", "text": "Ciao"}]',
			]
		);
	}

	// Una chiave da 3072 byte: con COMPACT, il default di alcuni server, la tabella non si creerebbe.
	public function test_the_redirects_do_not_depend_on_the_row_format_of_the_server(): void {
		$sql = '';
		add_filter(
			'query',
			static function ( string $query ) use ( &$sql ): string {
				if ( ! str_contains( $query, 'CREATE' ) ) {
					return $query;
				}
				$sql = $query;
				return 'SELECT 1';
			}
		);
		( require dirname( __DIR__, 2 ) . '/modules/seo/migrations/0001_redirects.php' )( $GLOBALS['wpdb'] );

		$this->assertStringContainsString( 'ROW_FORMAT=DYNAMIC', $sql );
	}

	public function test_all_tables_exist_as_innodb(): void {
		global $wpdb;
		$engines = $wpdb->get_results(
			$wpdb->prepare( 'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'barrio_' ) . '%' ),
			OBJECT_K
		);

		$this->assertEqualsCanonicalizing( array_map( [ Db::class, 'table' ], self::TABLES ), array_keys( $engines ) );
		$this->assertSame( [ 'InnoDB' ], array_values( array_unique( array_column( $engines, 'ENGINE' ) ) ) );
	}

	// MySQL salva REGEXP come regexp_like(), che MariaDB non ha: il dump di un sito non passerebbe dall'uno all'altro.
	public function test_no_check_uses_regexp(): void {
		global $wpdb;
		$clauses = $wpdb->get_col(
			$wpdb->prepare( 'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'b' ) . '%' )
		);

		$this->assertNotEmpty( $clauses );
		$this->assertSame( [], preg_grep( '/regexp_like|\b(regexp|rlike)\b/i', $clauses ) );
	}

	/** @return array<string, array{string, string}> */
	public static function rejected_writes(): array {
		$file = "INSERT INTO {entry_files} (entry_id, field_id, stored_path, original_name, mime_type, size_bytes, created_at) VALUES (%s, %s, '%s', 'cv.pdf', 'application/pdf', 1, '2026-01-01')";
		$fk   = 'a foreign key constraint fails';

		return [
			// CHECK.
			'form status outside the enum'           => [ "UPDATE {forms} SET status = 'Active' WHERE id = {form}", '{p}bf_status_chk' ],
			'form text lang uppercase'               => [ "UPDATE {form_i18n} SET lang = 'IT' WHERE form_id = {form}", '{p}bfi_lang_chk' ],
			'success url without a scheme'           => [ "UPDATE {form_i18n} SET success_url = 'example.com/grazie' WHERE form_id = {form}", '{p}bfi_url_chk' ],
			'success url with javascript'            => [ "UPDATE {form_i18n} SET success_url = 'javascript:alert(1)' WHERE form_id = {form}", '{p}bfi_url_chk' ],
			'is_enabled not 0 or 1'                  => [ 'UPDATE {form_notifications} SET is_enabled = 2 WHERE id = {notification}', '{p}bfn_enabled_chk' ],
			'attach_files not 0 or 1'                => [ 'UPDATE {form_notifications} SET attach_files = 2 WHERE id = {notification}', '{p}bfn_attach_chk' ],
			'notification conditions a list'         => [ "UPDATE {form_notifications} SET conditions = '[]' WHERE id = {notification}", '{p}bfn_cond_chk' ],
			'notification text lang a locale'        => [ "UPDATE {form_notifications_i18n} SET lang = 'en_US' WHERE notification_id = {notification}", '{p}bfni_lang_chk' ],
			'integration slug with uppercase'        => [ "UPDATE {form_integrations} SET slug = 'Mailchimp' WHERE id = {integration}", '{p}bfg_slug_chk' ],
			'integration is_enabled not 0 or 1'      => [ 'UPDATE {form_integrations} SET is_enabled = 2 WHERE id = {integration}', '{p}bfg_enabled_chk' ],
			'integration settings a list'            => [ "UPDATE {form_integrations} SET settings = '[]' WHERE id = {integration}", '{p}bfg_settings_chk' ],
			'integration conditions a string'        => [ "UPDATE {form_integrations} SET conditions = '\"x\"' WHERE id = {integration}", '{p}bfg_cond_chk' ],
			'integration text lang uppercase'        => [ "UPDATE {form_integrations_i18n} SET lang = 'EN' WHERE integration_id = {integration}", '{p}bfgi_lang_chk' ],
			'integration texts a list'               => [ "UPDATE {form_integrations_i18n} SET settings = '[]' WHERE integration_id = {integration}", '{p}bfgi_json_chk' ],
			'field key with uppercase'               => [ "UPDATE {form_fields} SET field_key = 'Email' WHERE id = {email}", '{p}bff_key_chk' ],
			'field key starting with a digit'        => [ "UPDATE {form_fields} SET field_key = '2email' WHERE id = {email}", '{p}bff_key_chk' ],
			'is_required not 0 or 1'                 => [ 'UPDATE {form_fields} SET is_required = 2 WHERE id = {email}', '{p}bff_required_chk' ],
			'field config not an object'             => [ "UPDATE {form_fields} SET config = '[]' WHERE id = {email}", '{p}bff_config_chk' ],
			'field conditions a string'              => [ "UPDATE {form_fields} SET conditions = '\"x\"' WHERE id = {email}", '{p}bff_cond_chk' ],
			'field text lang uppercase'              => [ "UPDATE {form_fields_i18n} SET lang = 'PT-BR' WHERE field_id = {email}", '{p}bffi_lang_chk' ],
			'field options a list'                   => [ "UPDATE {form_fields_i18n} SET options = '[\"a\"]' WHERE field_id = {email}", '{p}bffi_options_chk' ],
			'is_read not 0 or 1'                     => [ 'UPDATE {entries} SET is_read = 2 WHERE id = {entry}', '{p}be_read_chk' ],
			'entry lang as a word'                   => [ "UPDATE {entries} SET lang = 'italian' WHERE id = {entry}", '{p}be_lang_chk' ],
			'entry without lang'                     => [ 'UPDATE {entries} SET lang = NULL WHERE id = {entry}', '{p}be_lang_chk' ],
			'source url with a query string'         => [ "UPDATE {entries} SET source_url = 'https://example.com/?gclid=x' WHERE id = {entry}", '{p}be_url_chk' ],
			'source url with a fragment'             => [ "UPDATE {entries} SET source_url = 'https://example.com/#form' WHERE id = {entry}", '{p}be_url_chk' ],
			'empty file'                             => [ 'UPDATE {entry_files} SET size_bytes = 0 WHERE entry_id = {entry}', '{p}befi_size_chk' ],
			'note level outside the enum'            => [ "UPDATE {entry_notes} SET level = 'warning' WHERE entry_id = {entry}", '{p}ben_level_chk' ],
			'redirect source without a slash'        => [ "UPDATE {redirects} SET source = 'old' WHERE id = {redirect}", '{p}br_source_chk' ],
			'redirect source with the domain'        => [ "UPDATE {redirects} SET source = 'https://example.com/old' WHERE id = {redirect}", '{p}br_source_chk' ],
			'redirect source with a final slash'     => [ "UPDATE {redirects} SET source = '/old/' WHERE id = {redirect}", '{p}br_source_chk' ],
			'final slash before the query string'    => [ "UPDATE {redirects} SET source = '/old/?page=2' WHERE id = {redirect}", '{p}br_source_chk' ],
			'redirect code outside the enum'         => [ 'UPDATE {redirects} SET code = 303 WHERE id = {redirect}', '{p}br_code_chk' ],
			'410 with a target'                      => [ 'UPDATE {redirects} SET code = 410 WHERE id = {redirect}', '{p}br_target_chk' ],
			'301 without a target'                   => [ 'UPDATE {redirects} SET target = NULL WHERE id = {redirect}', '{p}br_target_chk' ],
			'redirect target with javascript'        => [ "UPDATE {redirects} SET target = 'javascript:alert(1)' WHERE id = {redirect}", '{p}br_url_chk' ],
			'redirect is_auto not 0 or 1'            => [ 'UPDATE {redirects} SET is_auto = 2 WHERE id = {redirect}', '{p}br_auto_chk' ],
			'banner is_enabled not 0 or 1'           => [ 'UPDATE {banners} SET is_enabled = 2 WHERE id = {banner}', '{p}bb_enabled_chk' ],
			'banner ending before it starts'         => [ "UPDATE {banners} SET starts_at = '2030-02-01', ends_at = '2030-01-01' WHERE id = {banner}", '{p}bb_period_chk' ],
			'banner ending when it starts'           => [ "UPDATE {banners} SET starts_at = '2030-01-01', ends_at = '2030-01-01' WHERE id = {banner}", '{p}bb_period_chk' ],
			'banner new_tab not 0 or 1'              => [ 'UPDATE {banners} SET new_tab = 2 WHERE id = {banner}', '{p}bb_tab_chk' ],
			'banner text lang uppercase'             => [ "UPDATE {banners_i18n} SET lang = 'IT' WHERE banner_id = {banner}", '{p}bbi_lang_chk' ],
			'empty banner text'                      => [ "UPDATE {banners_i18n} SET text = '' WHERE banner_id = {banner}", '{p}bbi_text_chk' ],
			'banner link without a scheme'           => [ "UPDATE {banners_i18n} SET link_url = 'example.com/saldi' WHERE banner_id = {banner}", '{p}bbi_url_chk' ],
			'banner link with javascript'            => [ "UPDATE {banners_i18n} SET link_url = 'javascript:alert(1)' WHERE banner_id = {banner}", '{p}bbi_url_chk' ],
			'popup is_enabled not 0 or 1'            => [ 'UPDATE {popups} SET is_enabled = 2 WHERE id = {popup}', '{p}bp_enabled_chk' ],
			'popup ending before it starts'          => [ "UPDATE {popups} SET starts_at = '2030-02-01', ends_at = '2030-01-01' WHERE id = {popup}", '{p}bp_period_chk' ],
			'popup ending when it starts'            => [ "UPDATE {popups} SET starts_at = '2030-01-01', ends_at = '2030-01-01' WHERE id = {popup}", '{p}bp_period_chk' ],
			'popup image 0'                          => [ 'UPDATE {popups} SET image_id = 0 WHERE id = {popup}', '{p}bp_image_chk' ],
			'popup settings a list'                  => [ "UPDATE {popups} SET settings = '[]' WHERE id = {popup}", '{p}bp_settings_chk' ],
			'popup text lang uppercase'              => [ "UPDATE {popups_i18n} SET lang = 'IT' WHERE popup_id = {popup}", '{p}bpi_lang_chk' ],
			'empty popup title'                      => [ "UPDATE {popups_i18n} SET title = '' WHERE popup_id = {popup}", '{p}bpi_title_chk' ],
			'popup link without a scheme'            => [ "UPDATE {popups_i18n} SET link_url = 'example.com/news' WHERE popup_id = {popup}", '{p}bpi_url_chk' ],
			'popup link with javascript'             => [ "UPDATE {popups_i18n} SET link_url = 'javascript:alert(1)' WHERE popup_id = {popup}", '{p}bpi_url_chk' ],
			'popup button without a link'            => [ "UPDATE {popups_i18n} SET button_label = 'Iscriviti', link_url = NULL WHERE popup_id = {popup}", '{p}bpi_button_chk' ],
			'list of comments'                       => [ "UPDATE {columns} SET list_key = 'comments' WHERE column_key = 'title'", '{p}bcol_list_chk' ],
			'post type with uppercase'               => [ "UPDATE {columns} SET list_key = 'post/Page' WHERE column_key = 'title'", '{p}bcol_list_chk' ],
			'list without its type'                  => [ "UPDATE {columns} SET list_key = 'post/' WHERE column_key = 'title'", '{p}bcol_list_chk' ],
			'list of terms'                          => [ "UPDATE {columns} SET list_key = 'term/category' WHERE column_key = 'title'", '{p}bcol_list_chk' ],
			'column key with a space'                => [ "UPDATE {columns} SET column_key = 'my column' WHERE column_key = 'title'", '{p}bcol_key_chk' ],
			'column key with markup'                 => [ "UPDATE {columns} SET column_key = '<b>' WHERE column_key = 'title'", '{p}bcol_key_chk' ],
			'empty column key'                       => [ "UPDATE {columns} SET column_key = '' WHERE column_key = 'title'", '{p}bcol_key_chk' ],
			'column in position 30'                  => [ "UPDATE {columns} SET position = 30 WHERE column_key = 'title'", '{p}bcol_position_chk' ],
			'empty label'                            => [ "UPDATE {columns} SET label = '' WHERE column_key = 'title'", '{p}bcol_label_chk' ],
			'label of spaces'                        => [ "UPDATE {columns} SET label = '   ' WHERE column_key = 'title'", '{p}bcol_label_chk' ],
			'label of a removed column'              => [ "INSERT INTO {columns} (list_key, column_key, label) VALUES ('post/post', 'author', 'By')", '{p}bcol_label_shown_chk' ],
			'custom field removed'                   => [ "UPDATE {columns} SET position = NULL WHERE meta_key = '_price'", '{p}bcol_meta_chk' ],
			'custom field without a format'          => [ "UPDATE {columns} SET format = NULL WHERE meta_key = '_price'", '{p}bcol_meta_chk' ],
			'custom field with the key of another'   => [ "UPDATE {columns} SET meta_key = '_sku' WHERE meta_key = '_price'", '{p}bcol_meta_chk' ],
			'custom field key without a meta'        => [ "UPDATE {columns} SET meta_key = NULL, format = NULL WHERE meta_key = '_price'", '{p}bcol_meta_chk' ],
			'format of a list column'                => [ "UPDATE {columns} SET format = 'text' WHERE column_key = 'title'", '{p}bcol_meta_chk' ],
			'custom field with choices'              => [ "UPDATE {columns} SET format = 'choices' WHERE meta_key = '_price'", '{p}bcol_format_chk' ],
			'format with uppercase'                  => [ "UPDATE {columns} SET format = 'Number' WHERE meta_key = '_price'", '{p}bcol_format_chk' ],
			'date storage outside the enum'          => [ "UPDATE {columns} SET format = 'date', date_storage = 'd/m/Y' WHERE meta_key = '_price'", '{p}bcol_storage_chk' ],
			'date without its storage'               => [ "UPDATE {columns} SET format = 'date' WHERE meta_key = '_price'", '{p}bcol_date_chk' ],
			'storage of a number'                    => [ "UPDATE {columns} SET date_storage = 'Ymd' WHERE meta_key = '_price'", '{p}bcol_date_chk' ],
			'ability without a namespace'            => [ "UPDATE {agents_log} SET ability = 'content-create' WHERE id = {log}", '{p}bal_ability_chk' ],
			'ability with uppercase'                 => [ "UPDATE {agents_log} SET ability = 'barrio-suite/Content-create' WHERE id = {log}", '{p}bal_ability_chk' ],
			'ability with an underscore'             => [ "UPDATE {agents_log} SET ability = 'barrio-suite/content_create' WHERE id = {log}", '{p}bal_ability_chk' ],
			'log status outside the enum'            => [ "UPDATE {agents_log} SET status = 'OK' WHERE id = {log}", '{p}bal_status_chk' ],
			'channel outside the enum'               => [ "UPDATE {agents_log} SET channel = 'MCP' WHERE id = {log}", '{p}bal_channel_chk' ],
			'call without a channel'                 => [ "INSERT INTO {agents_log} (ability, status, summary, created_at) VALUES ('a/b', 'ok', 'x', '2026-01-01')", '{p}bal_channel_chk' ],
			'object type outside the enum'           => [ "UPDATE {agents_log} SET object_type = 'page' WHERE id = {log}", '{p}bal_type_chk' ],
			'object type without its id'             => [ 'UPDATE {agents_log} SET object_id = NULL WHERE id = {log}', '{p}bal_object_chk' ],
			'object id without its type'             => [ 'UPDATE {agents_log} SET object_type = NULL WHERE id = {log}', '{p}bal_object_chk' ],
			'object id 0'                            => [ 'UPDATE {agents_log} SET object_id = 0 WHERE id = {log}', '{p}bal_object_id_chk' ],
			'empty summary'                          => [ "UPDATE {agents_log} SET summary = '' WHERE id = {log}", '{p}bal_summary_chk' ],
			'summary of spaces'                      => [ "UPDATE {agents_log} SET summary = '   ' WHERE id = {log}", '{p}bal_summary_chk' ],
			'undo an object'                         => [ "UPDATE {agents_log} SET revert = '{\"method\": \"PUT\"}' WHERE id = {undo_log}", '{p}bal_revert_chk' ],
			'undo with no requests'                  => [ "UPDATE {agents_log} SET revert = '[]' WHERE id = {undo_log}", '{p}bal_revert_chk' ],
			'undo of a failed call'                  => [ "UPDATE {agents_log} SET status = 'error' WHERE id = {undo_log}", '{p}bal_revert_ok_chk' ],
			'undo of a denied call'                  => [ "UPDATE {agents_log} SET status = 'denied' WHERE id = {undo_log}", '{p}bal_revert_ok_chk' ],
			'undone without an undo'                 => [ "UPDATE {agents_log} SET undone_at = '2026-01-02' WHERE id = {log}", '{p}bal_undone_chk' ],
			'undone before the call'                 => [ "UPDATE {agents_log} SET undone_at = '2025-12-31' WHERE id = {undo_log}", '{p}bal_undone_chk' ],
			'conversation of user 0'                 => [ 'UPDATE {agents_chats} SET user_id = 0 WHERE id = {chat}', '{p}bac_user_chk' ],
			'empty conversation title'               => [ "UPDATE {agents_chats} SET title = '' WHERE id = {chat}", '{p}bac_title_chk' ],
			'conversation title of spaces'           => [ "UPDATE {agents_chats} SET title = '  ' WHERE id = {chat}", '{p}bac_title_chk' ],
			'conversation contents an object'        => [ "UPDATE {agents_chats} SET contents = '{\"role\": \"user\"}' WHERE id = {chat}", '{p}bac_contents_chk' ],
			'conversation without contents'          => [ "UPDATE {agents_chats} SET contents = '[]' WHERE id = {chat}", '{p}bac_contents_chk' ],
			'conversation messages an object'        => [ "UPDATE {agents_chats} SET messages = '{}' WHERE id = {chat}", '{p}bac_messages_chk' ],
			'conversation without messages'          => [ "UPDATE {agents_chats} SET messages = '[]' WHERE id = {chat}", '{p}bac_messages_chk' ],
			'conversation updated before it started' => [ "UPDATE {agents_chats} SET updated_at = '2025-12-31' WHERE id = {chat}", '{p}bac_updated_chk' ],
			'conversation of MCP'                    => [ "UPDATE {agents_chats} SET channel = 'mcp' WHERE id = {chat}", '{p}bac_channel_chk' ],
			'conversation channel with uppercase'    => [ "UPDATE {agents_chats} SET channel = 'WhatsApp' WHERE id = {chat}", '{p}bac_channel_chk' ],
			'empty piece of a message'               => [ 'UPDATE {agents_embeddings} SET length = 0 WHERE id = {piece}', '{p}bae_length_chk' ],
			'embedding model with uppercase'         => [ "UPDATE {agents_embeddings} SET model = 'Gemini-embedding-2' WHERE id = {piece}", '{p}bae_model_chk' ],
			'empty embedding model'                  => [ "UPDATE {agents_embeddings} SET model = '' WHERE id = {piece}", '{p}bae_model_chk' ],
			'embedding of 5 bytes'                   => [ "UPDATE {agents_embeddings} SET embedding = 'abcde' WHERE id = {piece}", '{p}bae_bytes_chk' ],
			'empty embedding'                        => [ "UPDATE {agents_embeddings} SET embedding = '' WHERE id = {piece}", '{p}bae_bytes_chk' ],
			'embedding model without the embedding'  => [ 'UPDATE {agents_embeddings} SET embedding = NULL WHERE id = {piece}', '{p}bae_embedded_chk' ],
			'embedding without its model'            => [ "UPDATE {agents_embeddings} SET embedding = 'abcd' WHERE id = {missing}", '{p}bae_embedded_chk' ],
			'source type outside the enum'           => [ "UPDATE {chatbot_sources} SET type = 'Text' WHERE id = {text_source}", '{p}bcs_type_chk' ],
			'content without its post'               => [ 'UPDATE {chatbot_sources} SET post_id = NULL WHERE id = {post_source}', '{p}bcs_post_chk' ],
			'document with a post'                   => [ 'UPDATE {chatbot_sources} SET post_id = 13 WHERE id = {document}', '{p}bcs_post_chk' ],
			'link without its attachment'            => [ 'UPDATE {chatbot_sources} SET post_id = NULL WHERE id = {link_source}', '{p}bcs_post_chk' ],
			'post 0'                                 => [ 'UPDATE {chatbot_sources} SET post_id = 0 WHERE id = {post_source}', '{p}bcs_post_id_chk' ],
			'content in every language'              => [ 'UPDATE {chatbot_sources} SET lang = NULL WHERE id = {post_source}', '{p}bcs_post_data_chk' ],
			'content with a text of its own'         => [ "UPDATE {chatbot_sources} SET content = 'Chi siamo' WHERE id = {post_source}", '{p}bcs_post_data_chk' ],
			'content with a context'                 => [ "UPDATE {chatbot_sources} SET context = 'Vale nel 2027' WHERE id = {post_source}", '{p}bcs_post_data_chk' ],
			'source lang uppercase'                  => [ "UPDATE {chatbot_sources} SET lang = 'IT' WHERE id = {text_source}", '{p}bcs_lang_chk' ],
			'content with a title of its own'        => [ "UPDATE {chatbot_sources} SET title = 'Chi siamo' WHERE id = {post_source}", '{p}bcs_titled_chk' ],
			'document without a title'               => [ 'UPDATE {chatbot_sources} SET title = NULL WHERE id = {document}', '{p}bcs_titled_chk' ],
			'link with a title of its own'           => [ "UPDATE {chatbot_sources} SET title = 'Listino' WHERE id = {link_source}", '{p}bcs_titled_chk' ],
			'empty source title'                     => [ "UPDATE {chatbot_sources} SET title = '' WHERE id = {document}", '{p}bcs_title_chk' ],
			'source title of spaces'                 => [ "UPDATE {chatbot_sources} SET title = '   ' WHERE id = {text_source}", '{p}bcs_title_chk' ],
			'text without its text'                  => [ 'UPDATE {chatbot_sources} SET content = NULL WHERE id = {text_source}', '{p}bcs_text_chk' ],
			'empty source text'                      => [ "UPDATE {chatbot_sources} SET content = '' WHERE id = {text_source}", '{p}bcs_content_chk' ],
			'empty context'                          => [ "UPDATE {chatbot_sources} SET context = ' ' WHERE id = {text_source}", '{p}bcs_context_chk' ],
			'source is_enabled not 0 or 1'           => [ 'UPDATE {chatbot_sources} SET is_enabled = 2 WHERE id = {post_source}', '{p}bcs_enabled_chk' ],
			'hash not an md5'                        => [ "UPDATE {chatbot_sources} SET hash = 'abc' WHERE id = {post_source}", '{p}bcs_hash_chk' ],
			'hash with uppercase'                    => [ "UPDATE {chatbot_sources} SET hash = UPPER(MD5('x')) WHERE id = {post_source}", '{p}bcs_hash_chk' ],
			'file name with a path'                  => [ "UPDATE {chatbot_sources} SET file = '../../wp-config.php' WHERE id = {document}", '{p}bcs_file_chk' ],
			'file name without its extension'        => [ "UPDATE {chatbot_sources} SET file = MD5('x') WHERE id = {document}", '{p}bcs_file_chk' ],
			'text with a file'                       => [ "UPDATE {chatbot_sources} SET file = CONCAT(MD5('x'), '.pdf') WHERE id = {text_source}", '{p}bcs_file_type_chk' ],
			'link with a file'                       => [ "UPDATE {chatbot_sources} SET file = CONCAT(MD5('x'), '.pdf') WHERE id = {link_source}", '{p}bcs_file_type_chk' ],
			'file without its page'                  => [ 'UPDATE {chatbot_sources} SET page = NULL WHERE id = {document}', '{p}bcs_page_chk' ],
			'page of a document without its file'    => [ 'UPDATE {chatbot_sources} SET file = NULL WHERE id = {document}', '{p}bcs_page_chk' ],
			'text with a page'                       => [ 'UPDATE {chatbot_sources} SET page = 2 WHERE id = {text_source}', '{p}bcs_page_type_chk' ],
			'content with a page'                    => [ 'UPDATE {chatbot_sources} SET page = 1 WHERE id = {post_source}', '{p}bcs_page_type_chk' ],
			'checksum not an md5'                    => [ "UPDATE {chatbot_sources} SET checksum = 'abc' WHERE id = {link_source}", '{p}bcs_checksum_chk' ],
			'checksum with uppercase'                => [ "UPDATE {chatbot_sources} SET checksum = UPPER(MD5('x')) WHERE id = {link_source}", '{p}bcs_checksum_chk' ],
			'document with a checksum'               => [ "UPDATE {chatbot_sources} SET checksum = MD5('x') WHERE id = {document}", '{p}bcs_checksum_type_chk' ],
			'empty source error'                     => [ "UPDATE {chatbot_sources} SET error = '' WHERE id = {document}", '{p}bcs_error_chk' ],
			'source updated before it was created'   => [ "UPDATE {chatbot_sources} SET updated_at = '2025-12-31' WHERE id = {text_source}", '{p}bcs_updated_chk' ],
			'empty chunk'                            => [ "UPDATE {chatbot_chunks} SET text = '' WHERE id = {chunk}", '{p}bcc_text_chk' ],
			'chunk of spaces'                        => [ "UPDATE {chatbot_chunks} SET text = '   ' WHERE id = {chunk}", '{p}bcc_text_chk' ],
			'chunk model with uppercase'             => [ "UPDATE {chatbot_chunks} SET model = 'Gemini-embedding-2' WHERE id = {chunk}", '{p}bcc_model_chk' ],
			'empty chunk model'                      => [ "UPDATE {chatbot_chunks} SET model = '' WHERE id = {chunk}", '{p}bcc_model_chk' ],
			'chunk embedding of 5 bytes'             => [ "UPDATE {chatbot_chunks} SET embedding = 'abcde' WHERE id = {chunk}", '{p}bcc_bytes_chk' ],
			'empty chunk embedding'                  => [ "UPDATE {chatbot_chunks} SET embedding = '' WHERE id = {chunk}", '{p}bcc_bytes_chk' ],
			'chunk model without the embedding'      => [ 'UPDATE {chatbot_chunks} SET embedding = NULL WHERE id = {chunk}', '{p}bcc_embedded_chk' ],
			'chunk embedding without its model'      => [ "UPDATE {chatbot_chunks} SET embedding = 'abcd' WHERE id = {bare_chunk}", '{p}bcc_embedded_chk' ],
			'more unanswered than requests'          => [ "UPDATE {ai_usage} SET unanswered = 4 WHERE day = '2026-01-01'", '{p}bau_unanswered_chk' ],
			'AI feature that does not exist'         => [ "INSERT INTO {ai_usage} (day, feature) VALUES ('2026-01-01', 'mcp')", '{p}bau_feature_chk' ],
			'unanswered of the chat'                 => [ "INSERT INTO {ai_usage} (day, feature, requests, unanswered) VALUES ('2026-01-01', 'chat', 1, 1)", '{p}bau_chatbot_chk' ],
			'conversation token too short'           => [ "UPDATE {chatbot_conversations} SET token = 'abc' WHERE id = {conversation}", '{p}bcv_token_chk' ],
			'conversation token with uppercase'      => [ 'UPDATE {chatbot_conversations} SET token = UPPER(token) WHERE id = {conversation}', '{p}bcv_token_chk' ],
			'saved conversation lang uppercase'      => [ "UPDATE {chatbot_conversations} SET lang = 'IT' WHERE id = {conversation}", '{p}bcv_lang_chk' ],
			'saved conversation an object'           => [ "UPDATE {chatbot_conversations} SET messages = '{}' WHERE id = {conversation}", '{p}bcv_messages_chk' ],
			'saved conversation without messages'    => [ "UPDATE {chatbot_conversations} SET messages = '[]' WHERE id = {conversation}", '{p}bcv_messages_chk' ],
			'saved conversation updated before'      => [ "UPDATE {chatbot_conversations} SET updated_at = '2025-12-31' WHERE id = {conversation}", '{p}bcv_updated_chk' ],

			// FOREIGN KEY: righe figlie senza padre.
			'texts of a missing form'                => [ "INSERT INTO {form_i18n} (form_id, lang, submit_label) VALUES (999999, 'it', 'Invia')", '{p}bfi_form_fk' ],
			'notification of a missing form'         => [ "INSERT INTO {form_notifications} (form_id, name, recipients, position) VALUES (999999, 'Admin', 'a@example.com', 0)", '{p}bfn_form_fk' ],
			'texts of a missing notification'        => [ "INSERT INTO {form_notifications_i18n} (notification_id, lang, subject, body) VALUES (999999, 'it', 'S', 'B')", '{p}bfni_notif_fk' ],
			'integration of a missing form'          => [ "INSERT INTO {form_integrations} (form_id, slug, settings) VALUES (999999, 'mailchimp', '{}')", '{p}bfg_form_fk' ],
			'texts of a missing integration'         => [ "INSERT INTO {form_integrations_i18n} (integration_id, lang, settings) VALUES (999999, 'it', '{}')", '{p}bfgi_integ_fk' ],
			'version of a missing form'              => [ "INSERT INTO {form_versions} (form_id, version, created_at) VALUES (999999, 1, '2026-01-01')", '{p}bfv_form_fk' ],
			'field of a missing version'             => [ "INSERT INTO {form_fields} (version_id, field_key, type, position, config) VALUES (999999, 'x', 'text', 0, '{}')", '{p}bff_version_fk' ],
			'texts of a missing field'               => [ "INSERT INTO {form_fields_i18n} (field_id, lang, label) VALUES (999999, 'en', 'X')", '{p}bffi_field_fk' ],
			'entry on a version of another form'     => [ "INSERT INTO {entries} (form_id, version_id, lang, created_at) VALUES ({form}, {other_version}, 'it', '2026-01-01')", '{p}be_version_fk' ],
			'value of a missing entry'               => [ "INSERT INTO {entry_values} (entry_id, field_id, value) VALUES (999999, {email}, 'x')", '{p}bev_entry_fk' ],
			'value of a missing field'               => [ "INSERT INTO {entry_values} (entry_id, field_id, value) VALUES ({entry}, 999999, 'x')", '{p}bev_field_fk' ],
			'file of a missing entry'                => [ sprintf( $file, 999999, '{cv}', 'new1' ), '{p}befi_entry_fk' ],
			'file of a missing field'                => [ sprintf( $file, '{entry}', 999999, 'new2' ), '{p}befi_field_fk' ],
			'texts of a missing banner'              => [ "INSERT INTO {banners_i18n} (banner_id, lang, text) VALUES (999999, 'it', 'Saldi')", '{p}bbi_banner_fk' ],
			'texts of a missing popup'               => [ "INSERT INTO {popups_i18n} (popup_id, lang, title) VALUES (999999, 'it', 'Newsletter')", '{p}bpi_popup_fk' ],
			'note of a missing entry'                => [ "INSERT INTO {entry_notes} (entry_id, source, level, message, created_at) VALUES (999999, 'admin', 'info', 'x', '2026-01-01')", '{p}ben_entry_fk' ],
			'piece of a missing conversation'        => [ "INSERT INTO {agents_embeddings} (chat_id, message, start, length, created_at) VALUES (999999, 0, 0, 1, '2026-01-01')", '{p}bae_chat_fk' ],
			'chunk of a missing source'              => [ "INSERT INTO {chatbot_chunks} (source_id, position, text) VALUES (999999, 0, 'x')", '{p}bcc_source_fk' ],
			'link of a missing content'              => [ 'INSERT INTO {chatbot_links} (source_id, link_id) VALUES (999999, {link_source})', '{p}bcl_source_fk' ],
			'link to a missing file'                 => [ 'INSERT INTO {chatbot_links} (source_id, link_id) VALUES ({post_source}, 999999)', '{p}bcl_link_fk' ],

			// FOREIGN KEY RESTRICT: i padri con dati storici o file non si cancellano.
			'form with entries'                      => [ 'DELETE FROM {forms} WHERE id = {form}', $fk ],
			'version used by an entry'               => [ 'DELETE FROM {form_versions} WHERE id = {bare_version}', '{p}be_version_fk' ],
			'field with values'                      => [ 'DELETE FROM {form_fields} WHERE id = {email}', '{p}bev_field_fk' ],
			'field with files'                       => [ 'DELETE FROM {form_fields} WHERE id = {cv}', '{p}befi_field_fk' ],
			'entry with files'                       => [ 'DELETE FROM {entries} WHERE id = {entry}', '{p}befi_entry_fk' ],

			// UNIQUE e PRIMARY KEY composte. form_id_id non si può violare (contiene la PK): serve alla FK di entries.
			'two form texts, same lang'              => [ "INSERT INTO {form_i18n} (form_id, lang, submit_label) VALUES ({form}, 'it', 'Invia')", 'PRIMARY' ],
			'two notifications in the same position' => [ "INSERT INTO {form_notifications} (form_id, name, recipients, position) VALUES ({form}, 'Copy', 'a@example.com', 0)", 'form_position' ],
			'two notification texts, same lang'      => [ "INSERT INTO {form_notifications_i18n} (notification_id, lang, subject, body) VALUES ({notification}, 'it', 'S', 'B')", 'PRIMARY' ],
			'the same integration twice in a form'   => [ "INSERT INTO {form_integrations} (form_id, slug, settings) VALUES ({form}, 'mailchimp', '{}')", 'form_slug' ],
			'two integration texts, same lang'       => [ "INSERT INTO {form_integrations_i18n} (integration_id, lang, settings) VALUES ({integration}, 'it', '{}')", 'PRIMARY' ],
			'two versions with the same number'      => [ "INSERT INTO {form_versions} (form_id, version, created_at) VALUES ({form}, 1, '2026-01-01')", 'form_version' ],
			'two fields with the same key'           => [ "INSERT INTO {form_fields} (version_id, field_key, type, position, config) VALUES ({version}, 'email', 'text', 9, '{}')", 'version_key' ],
			'two fields in the same position'        => [ "INSERT INTO {form_fields} (version_id, field_key, type, position, config) VALUES ({version}, 'other', 'text', 0, '{}')", 'version_position' ],
			'two field texts, same lang'             => [ "INSERT INTO {form_fields_i18n} (field_id, lang, label) VALUES ({email}, 'pt-br', 'X')", 'PRIMARY' ],
			'two values in the same position'        => [ "INSERT INTO {entry_values} (entry_id, field_id, position, value) VALUES ({entry}, {email}, 0, 'b')", 'PRIMARY' ],
			'two files with the same path'           => [ sprintf( $file, '{entry}', '{cv}', 'a1b2c3' ), 'stored_path' ],
			'two banner texts, same lang'            => [ "INSERT INTO {banners_i18n} (banner_id, lang, text) VALUES ({banner}, 'it', 'Saldi')", 'PRIMARY' ],
			'two popup texts, same lang'             => [ "INSERT INTO {popups_i18n} (popup_id, lang, title) VALUES ({popup}, 'it', 'Newsletter')", 'PRIMARY' ],
			'two redirects from the same source'     => [ "INSERT INTO {redirects} (source, target, code, created_at, updated_at) VALUES ('/old', '/other', 302, '2026-01-01', '2026-01-01')", "source'" ],
			'the same column twice in a list'        => [ "INSERT INTO {columns} (list_key, column_key) VALUES ('post/post', 'title')", 'PRIMARY' ],
			'the same custom field twice in a list'  => [ "INSERT INTO {columns} (list_key, column_key, position, meta_key, format) VALUES ('post/post', CONCAT('barrio_meta_', MD5('_price')), 2, '_price', 'text')", 'PRIMARY' ],
			'two columns in the same position'       => [ "INSERT INTO {columns} (list_key, column_key, position) VALUES ('post/post', 'date', 0)", 'list_position' ],
			'the same piece of a message twice'      => [ "INSERT INTO {agents_embeddings} (chat_id, message, start, length, created_at) VALUES ({chat}, 0, 0, 9, '2026-01-01')", 'chunk' ],
			'the same content twice'                 => [ "INSERT INTO {chatbot_sources} (type, post_id, lang, created_at, updated_at) VALUES ('post', 12, 'en', '2026-01-01', '2026-01-01')", "post'" ],
			'the same file twice'                    => [ "INSERT INTO {chatbot_sources} (type, post_id, page, created_at, updated_at) VALUES ('link', 14, 1, '2026-01-01', '2026-01-01')", "post'" ],
			'two chunks in the same position'        => [ "INSERT INTO {chatbot_chunks} (source_id, position, text) VALUES ({post_source}, 0, 'x')", "chunk'" ],
			'the same link twice'                    => [ 'INSERT INTO {chatbot_links} (source_id, link_id) VALUES ({post_source}, {link_source})', 'PRIMARY' ],
			'two counters for a day'                 => [ "INSERT INTO {ai_usage} (day, feature) VALUES ('2026-01-01', 'chatbot')", 'PRIMARY' ],
			'two saved conversations, same token'    => [ "INSERT INTO {chatbot_conversations} (token, lang, messages, created_at, updated_at) VALUES (MD5('conversation'), 'en', '[1]', '2026-01-01', '2026-01-01')", "token'" ],
		];
	}

	/** @dataProvider rejected_writes */
	public function test_rejects( string $sql, string $error ): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		$result   = $wpdb->query( $this->sql( $sql ) );
		$wpdb->suppress_errors( $suppress );

		$this->assertFalse( $result, 'The database accepted: ' . $this->sql( $sql ) );
		$this->assertStringContainsString( $this->sql( $error ), $wpdb->last_error );
	}

	// I vincoli non devono essere più severi del necessario.
	/** @return array<string, array{string}> */
	public static function accepted_writes(): array {
		return [
			'closed form'                 => [ "UPDATE {forms} SET status = 'closed' WHERE id = {form}" ],
			'relative success url'        => [ "UPDATE {form_i18n} SET success_url = '/grazie/' WHERE form_id = {form}" ],
			'success url with a query'    => [ "UPDATE {form_i18n} SET success_url = 'https://example.com/grazie?ok=1' WHERE form_id = {form}" ],
			'standard success'            => [ 'UPDATE {form_i18n} SET success_message = NULL, success_url = NULL WHERE form_id = {form}' ],
			'conditional notification'    => [ "UPDATE {form_notifications} SET conditions = '{\"all\": []}' WHERE id = {notification}" ],
			'integration slug with dash'  => [ "UPDATE {form_integrations} SET slug = 'mail-up_2' WHERE id = {integration}" ],
			'field key with digits'       => [ "UPDATE {form_fields} SET field_key = 'email_2' WHERE id = {email}" ],
			'always visible field'        => [ 'UPDATE {form_fields} SET conditions = NULL WHERE id = {email}' ],
			'options as value: label'     => [ "UPDATE {form_fields_i18n} SET options = '{\"to\": \"Torino\"}' WHERE field_id = {email}" ],
			'lang with script subtag'     => [ "UPDATE {form_fields_i18n} SET lang = 'zh-hans' WHERE field_id = {email}" ],
			'three-letter lang'           => [ "UPDATE {entries} SET lang = 'fur' WHERE id = {entry}" ],
			'source url without a query'  => [ "UPDATE {entries} SET source_url = 'https://example.com/contatti/' WHERE id = {entry}" ],
			'redirect from the home'      => [ "UPDATE {redirects} SET source = '/' WHERE id = {redirect}" ],
			'source with a query string'  => [ "UPDATE {redirects} SET source = '/old?next=/a/' WHERE id = {redirect}" ],
			'sources differ by case'      => [ "INSERT INTO {redirects} (source, target, code, created_at, updated_at) VALUES ('/Old', '/new', 301, '2026-01-01', '2026-01-01')" ],
			'410 without a target'        => [ 'UPDATE {redirects} SET code = 410, target = NULL WHERE id = {redirect}' ],
			'absolute redirect target'    => [ "UPDATE {redirects} SET code = 308, target = 'https://example.com/new?a=1' WHERE id = {redirect}" ],
			'banner with only an end'     => [ "UPDATE {banners} SET starts_at = NULL, ends_at = '2030-01-01' WHERE id = {banner}" ],
			'banner with a period'        => [ "UPDATE {banners} SET starts_at = '2030-01-01', ends_at = '2030-01-01 00:00:01' WHERE id = {banner}" ],
			'relative banner link'        => [ "UPDATE {banners_i18n} SET link_url = '/saldi/' WHERE banner_id = {banner}" ],
			'banner text in emoji'        => [ "UPDATE {banners_i18n} SET text = '🎉' WHERE banner_id = {banner}" ],
			'popup without an image'      => [ 'UPDATE {popups} SET image_id = NULL WHERE id = {popup}' ],
			'popup with a period'         => [ "UPDATE {popups} SET starts_at = '2030-01-01', ends_at = '2030-01-01 00:00:01' WHERE id = {popup}" ],
			'popup link without button'   => [ "UPDATE {popups_i18n} SET link_url = '/news/', button_label = NULL WHERE popup_id = {popup}" ],
			'popup button with a link'    => [ "UPDATE {popups_i18n} SET link_url = 'https://example.com/', button_label = 'Vai' WHERE popup_id = {popup}" ],
			'column in another list'      => [ "INSERT INTO {columns} (list_key, column_key, position) VALUES ('post/page', 'title', 0)" ],
			'columns removed from a list' => [ "INSERT INTO {columns} (list_key, column_key) VALUES ('post/post', 'author'), ('post/post', 'comments')" ],
			'columns of other plugins'    => [ "INSERT INTO {columns} (list_key, column_key, position) VALUES ('post/product', 'wpseo-score-readability', 0), ('post/product', 'language_pt-br', 1), ('post/product', 'acf_field_6650a1b2c3d4e', 2)" ],
			'post type of 20 characters'  => [ "UPDATE {columns} SET list_key = 'post/abcdefghijklmnopqrst' WHERE column_key = 'title'" ],
			'column in position 29'       => [ "UPDATE {columns} SET position = 29 WHERE column_key = 'title'" ],
			'renamed column'              => [ "UPDATE {columns} SET label = 'Titolo 🎬' WHERE column_key = 'title'" ],
			'date saved as a timestamp'   => [ "UPDATE {columns} SET format = 'date', date_storage = 'U' WHERE meta_key = '_price'" ],
			'custom field not in ASCII'   => [ "INSERT INTO {columns} (list_key, column_key, position, meta_key, format) VALUES ('post/page', CONCAT('barrio_meta_', MD5('città')), 1, 'città', 'text')" ],
			'ability of the core'         => [ "UPDATE {agents_log} SET ability = 'core/content-query', object_type = NULL, object_id = NULL WHERE id = {log}" ],
			'denied call without object'  => [ "INSERT INTO {agents_log} (user_id, channel, ability, status, summary, created_at) VALUES (1, 'chat', 'barrio-suite/seo-update-settings', 'denied', 'Sorry, you are not allowed to do that.', '2026-01-01')" ],
			'call of a deleted user'      => [ 'UPDATE {agents_log} SET user_id = NULL WHERE id = {log}' ],
			'call from WhatsApp'          => [ "UPDATE {agents_log} SET channel = 'whatsapp' WHERE id = {log}" ],
			'object of every type'        => [ "INSERT INTO {agents_log} (channel, ability, status, object_type, object_id, summary, created_at) VALUES ('mcp', 'a/b', 'ok', 'redirect', 1, 'x', '2026-01-01'), ('mcp', 'a/b', 'ok', 'form', 1, 'x', '2026-01-01'), ('mcp', 'a/b', 'ok', 'popup', 1, 'x', '2026-01-01'), ('mcp', 'a/b', 'ok', 'banner', 1, 'x', '2026-01-01')" ],
			'summary not in ASCII'        => [ "UPDATE {agents_log} SET summary = 'Bozza «Chi siamo» creata ✏️' WHERE id = {log}" ],
			'undone once'                 => [ "UPDATE {agents_log} SET undone_at = '2026-01-01' WHERE id = {undo_log}" ],
			'undo of many requests'       => [ "UPDATE {agents_log} SET revert = '[[\"POST\", \"/a\", {}], [\"POST\", \"/b\", {}]]' WHERE id = {undo_log}" ],
			'conversation title in emoji' => [ "UPDATE {agents_chats} SET title = '👋 Ciao' WHERE id = {chat}" ],
			'two conversations of a user' => [ "INSERT INTO {agents_chats} (user_id, title, contents, messages, created_at, updated_at) VALUES (1, 'Ciao', '[1]', '[1]', '2026-01-01', '2026-01-01')" ],
			'chat of a deleted user'      => [ 'UPDATE {agents_chats} SET user_id = 999999 WHERE id = {chat}' ],
			'conversation from WhatsApp'  => [ "UPDATE {agents_chats} SET channel = 'whatsapp' WHERE id = {chat}" ],
			'piece still without vector'  => [ "INSERT INTO {agents_embeddings} (chat_id, message, start, length, created_at) VALUES ({chat}, 0, 4, 9, '2026-01-01')" ],
			'vector of another model'     => [ "UPDATE {agents_embeddings} SET model = 'text-multilingual-embedding-002' WHERE id = {piece}" ],
			'vector of any bytes'         => [ "UPDATE {agents_embeddings} SET embedding = UNHEX('0000803F00000000') WHERE id = {piece}" ],
			'another content'             => [ "INSERT INTO {chatbot_sources} (type, post_id, lang, created_at, updated_at) VALUES ('post', 13, 'en', '2026-01-01', '2026-01-01')" ],
			'many texts, none a content'  => [ "INSERT INTO {chatbot_sources} (type, title, content, created_at, updated_at) VALUES ('text', 'Resi', 'Entro 30 giorni.', '2026-01-01', '2026-01-01'), ('text', 'Returns', 'Within 30 days.', '2026-01-01', '2026-01-01')" ],
			'text in every language'      => [ 'UPDATE {chatbot_sources} SET lang = NULL WHERE id = {text_source}' ],
			'text without a context'      => [ 'UPDATE {chatbot_sources} SET context = NULL WHERE id = {text_source}' ],
			'source turned off'           => [ 'UPDATE {chatbot_sources} SET is_enabled = 0 WHERE id = {post_source}' ],
			'document extracted'          => [ "UPDATE {chatbot_sources} SET file = NULL, page = NULL, content = 'Pizza 8 €', context = 'Vale nel 2027, solo a Torino.', hash = MD5('Pizza 8 €') WHERE id = {document}" ],
			'document half extracted'     => [ "UPDATE {chatbot_sources} SET page = 21, content = 'Pagine 1-20' WHERE id = {document}" ],
			'document that failed'        => [ "UPDATE {chatbot_sources} SET file = NULL, page = NULL, error = 'Not a PDF.' WHERE id = {document}" ],
			'link extracted'              => [ "UPDATE {chatbot_sources} SET page = NULL, content = 'Listino 2027', context = 'Vale nel 2027.', checksum = MD5('listino'), hash = MD5('Listino 2027') WHERE id = {link_source}" ],
			'link half extracted'         => [ "UPDATE {chatbot_sources} SET page = 6, content = 'Pagine 1-5', checksum = MD5('listino') WHERE id = {link_source}" ],
			'link that failed'            => [ "UPDATE {chatbot_sources} SET page = NULL, error = 'Too large.' WHERE id = {link_source}" ],
			'link in one language'        => [ "UPDATE {chatbot_sources} SET lang = 'it' WHERE id = {link_source}" ],
			'image waiting for its text'  => [ "INSERT INTO {chatbot_sources} (type, lang, title, file, page, created_at, updated_at) VALUES ('file', 'it', 'Menu', CONCAT(MD5('menu'), '.webp'), 1, '2026-01-01', '2026-01-01')" ],
			'chunk in another source'     => [ "INSERT INTO {chatbot_chunks} (source_id, position, text) VALUES ({document}, 0, 'Pizza 8 €')" ],
			'a message more in the day'   => [ "INSERT INTO {ai_usage} (day, feature, requests, unanswered, input_tokens, output_tokens) VALUES ('2026-01-01', 'chatbot', 1, 1, 4000, 200) ON DUPLICATE KEY UPDATE requests = requests + 1, unanswered = unanswered + 1, input_tokens = input_tokens + 4000, output_tokens = output_tokens + 200" ],
			'a day without answers'       => [ "INSERT INTO {ai_usage} (day, feature, requests, unanswered) VALUES ('2026-01-02', 'chatbot', 2, 2)" ],
			'a message of the chat'       => [ "INSERT INTO {ai_usage} (day, feature, requests, input_tokens, output_tokens) VALUES ('2026-01-01', 'chat', 1, 9000, 400)" ],
			'an alt text after upload'    => [ "INSERT INTO {ai_usage} (day, feature, automatic) VALUES ('2026-01-01', 'alt', 1)" ],
		];
	}

	/** @dataProvider accepted_writes */
	public function test_accepts( string $sql ): void {
		global $wpdb;
		$this->assertNotFalse( $wpdb->query( $this->sql( $sql ) ), $wpdb->last_error );
	}

	public function test_deleting_an_entry_cascades_to_values_and_notes(): void {
		$this->query( 'DELETE FROM {entries} WHERE id = {entry_no_files}' );

		$this->assertSame( 0, $this->rows( 'entry_values', 'entry_id', $this->id['entry_no_files'] ) );
		$this->assertSame( 0, $this->rows( 'entry_notes', 'entry_id', $this->id['entry_no_files'] ) );
	}

	public function test_deleting_an_unused_version_cascades_to_fields_and_texts(): void {
		$this->query( 'DELETE FROM {form_versions} WHERE id = {unused_version}' );

		$this->assertSame( 0, $this->rows( 'form_fields', 'version_id', $this->id['unused_version'] ) );
		$this->assertSame( 0, $this->rows( 'form_fields_i18n', 'field_id', $this->id['unused_field'] ) );
	}

	public function test_deleting_a_form_without_entries_cascades_to_everything_it_owns(): void {
		$this->query( 'DELETE FROM {forms} WHERE id = {other_form}' );

		$this->assertSame( 0, $this->rows( 'form_versions', 'form_id', $this->id['other_form'] ) );
		$this->assertSame( 0, $this->rows( 'form_i18n', 'form_id', $this->id['other_form'] ) );
		$this->assertSame( 0, $this->rows( 'form_notifications', 'form_id', $this->id['other_form'] ) );
		$this->assertSame( 0, $this->rows( 'form_notifications_i18n', 'notification_id', $this->id['other_notif'] ) );
		$this->assertSame( 0, $this->rows( 'form_integrations', 'form_id', $this->id['other_form'] ) );
		$this->assertSame( 0, $this->rows( 'form_integrations_i18n', 'integration_id', $this->id['other_integ'] ) );
	}

	public function test_deleting_a_conversation_cascades_to_its_pieces(): void {
		$this->query( 'DELETE FROM {agents_chats} WHERE id = {chat}' );

		$this->assertSame( 0, $this->rows( 'agents_embeddings', 'chat_id', $this->id['chat'] ) );
	}

	public function test_a_conversation_is_of_the_page_by_default_and_listed_by_channel(): void {
		$this->assertSame( 'chat', Db::var( $this->sql( 'SELECT channel FROM {agents_chats} WHERE id = {chat}' ) ) );
		$this->assertSame( [ 'user_id', 'channel', 'updated_at' ], Db::col( $this->sql( "SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{agents_chats}' AND INDEX_NAME = 'user_channel_updated' ORDER BY SEQ_IN_INDEX" ) ) );
		$this->assertSame( '0', Db::var( $this->sql( "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{agents_chats}' AND INDEX_NAME = 'user_updated'" ) ) );
	}

	public function test_deleting_a_source_cascades_to_its_chunks(): void {
		$this->query( 'DELETE FROM {chatbot_sources} WHERE id = {post_source}' );

		$this->assertSame( 0, $this->rows( 'chatbot_chunks', 'source_id', $this->id['post_source'] ) );
	}

	public function test_deleting_a_content_or_a_file_cascades_to_its_links(): void {
		$this->query( 'DELETE FROM {chatbot_sources} WHERE id = {post_source}' );
		$this->assertSame( 1, $this->rows( 'chatbot_links', 'link_id', $this->id['link_source'] ), 'The other content still links it.' );

		$this->query( 'DELETE FROM {chatbot_sources} WHERE id = {link_source}' );
		$this->assertSame( 0, $this->rows( 'chatbot_links', 'source_id', $this->id['other_post'] ) );
	}

	public function test_deleting_a_popup_cascades_to_its_texts(): void {
		$this->query( 'DELETE FROM {popups} WHERE id = {popup}' );

		$this->assertSame( 0, $this->rows( 'popups_i18n', 'popup_id', $this->id['popup'] ) );
	}

	public function test_deleting_a_banner_cascades_to_its_texts(): void {
		$this->query( 'DELETE FROM {banners} WHERE id = {banner}' );

		$this->assertSame( 0, $this->rows( 'banners_i18n', 'banner_id', $this->id['banner'] ) );
	}

	/** @return array<string, array{string, list<string>}> */
	public static function enums(): array {
		return [
			'FormStatus'   => [ 'bf_status_chk', array_column( FormStatus::cases(), 'value' ) ],
			'NoteLevel'    => [ 'ben_level_chk', array_column( NoteLevel::cases(), 'value' ) ],
			'RedirectCode' => [ 'br_code_chk', array_map( 'strval', array_column( RedirectCode::cases(), 'value' ) ) ],
			'Format'       => [ 'bcol_format_chk', array_values( array_diff( array_column( Format::cases(), 'value' ), [ Format::Choices->value ] ) ) ],
			'DateStorage'  => [ 'bcol_storage_chk', array_column( DateStorage::cases(), 'value' ) ],
			'LogStatus'    => [ 'bal_status_chk', array_column( LogStatus::cases(), 'value' ) ],
			'ObjectType'   => [ 'bal_type_chk', array_column( ObjectType::cases(), 'value' ) ],
			'Channel'      => [ 'bal_channel_chk', array_column( Channel::cases(), 'value' ) ],
			'Chat channel' => [ 'bac_channel_chk', [ Channel::Chat->value, Channel::Whatsapp->value ] ],
			'SourceType'   => [ 'bcs_type_chk', array_column( SourceType::cases(), 'value' ) ],
			'AI feature'   => [ 'bau_feature_chk', array_keys( AiUsage::FEATURES ) ],
		];
	}

	/**
	 * @dataProvider enums
	 * @param list<string> $values
	 */
	public function test_enum_matches_check_constraint( string $constraint, array $values ): void {
		global $wpdb;
		$clause = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = %s',
				$wpdb->prefix . $constraint
			)
		);
		// MariaDB: `status` in ('active',…); MySQL: (`status` in (_utf8mb4\'active\',…)). I numeri senza apici.
		preg_match_all( "/'([^']*)'/", stripslashes( (string) $clause ), $quoted );
		preg_match_all( '/\b\d+\b/', (string) $clause, $numbers );

		$this->assertEqualsCanonicalizing( $values, $quoted[1] ?: $numbers[0], (string) $clause );
	}

	private function sql( string $template ): string {
		global $wpdb;
		return (string) preg_replace_callback(
			'/\{(\w+)\}/',
			fn( array $m ): string => match ( true ) {
				'p' === $m[1] => $wpdb->prefix,
				isset( $this->id[ $m[1] ] ) => (string) $this->id[ $m[1] ],
				default => Db::table( $m[1] ),
			},
			$template
		);
	}

	private function query( string $sql ): void {
		global $wpdb;
		$this->assertNotFalse( $wpdb->query( $this->sql( $sql ) ), $wpdb->last_error );
	}

	private function rows( string $table, string $column, int $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i = %d', Db::table( $table ), $column, $id ) );
	}

	/** @param array<string, scalar> $row */
	private function insert( string $table, array $row ): int {
		$dates = [
			'forms'                 => [ 'created_at', 'updated_at' ],
			'form_versions'         => [ 'created_at' ],
			'entries'               => [ 'created_at' ],
			'entry_files'           => [ 'created_at' ],
			'entry_notes'           => [ 'created_at' ],
			'redirects'             => [ 'created_at', 'updated_at' ],
			'banners'               => [ 'created_at', 'updated_at' ],
			'popups'                => [ 'created_at', 'updated_at' ],
			'agents_log'            => [ 'created_at' ],
			'agents_chats'          => [ 'created_at', 'updated_at' ],
			'agents_embeddings'     => [ 'created_at' ],
			'chatbot_sources'       => [ 'created_at', 'updated_at' ],
			'chatbot_conversations' => [ 'created_at', 'updated_at' ],
		];
		foreach ( $dates[ $table ] ?? [] as $column ) {
			$row[ $column ] = '2026-01-01 00:00:00';
		}
		return Db::insert( Db::table( $table ), $row );
	}

	// Testi e una notifica (con i suoi testi) per il form; restituisce l'id della notifica.
	private function settings( int $form_id ): int {
		$this->insert(
			'form_i18n',
			[
				'form_id'      => $form_id,
				'lang'         => 'it',
				'submit_label' => 'Invia',
			]
		);
		$id = $this->insert(
			'form_notifications',
			[
				'form_id'    => $form_id,
				'name'       => 'Admin',
				'recipients' => 'admin@example.com',
				'position'   => 0,
			]
		);
		$this->insert(
			'form_notifications_i18n',
			[
				'notification_id' => $id,
				'lang'            => 'it',
				'subject'         => 'Nuova richiesta',
				'body'            => '{{all_fields}}',
			]
		);
		return $id;
	}

	// Un'integrazione con le impostazioni in italiano; restituisce il suo id.
	private function integration( int $form_id ): int {
		$id = $this->insert(
			'form_integrations',
			[
				'form_id'  => $form_id,
				'slug'     => 'mailchimp',
				'settings' => '{}',
			]
		);
		$this->insert(
			'form_integrations_i18n',
			[
				'integration_id' => $id,
				'lang'           => 'it',
				'settings'       => '{"list_id": "abc"}',
			]
		);
		return $id;
	}

	private function version( int $form_id, int $number ): int {
		return $this->insert(
			'form_versions',
			[
				'form_id' => $form_id,
				'version' => $number,
			]
		);
	}

	private function field( int $version_id, string $key, int $position ): int {
		$id = $this->insert(
			'form_fields',
			[
				'version_id' => $version_id,
				'field_key'  => $key,
				'type'       => 'text',
				'position'   => $position,
				'config'     => '{}',
			]
		);
		$this->insert(
			'form_fields_i18n',
			[
				'field_id' => $id,
				'lang'     => 'pt-br',
				'label'    => ucfirst( $key ),
			]
		);
		return $id;
	}

	private function entry( int $version_id, bool $with_children = true ): int {
		$id = $this->insert(
			'entries',
			[
				'form_id'    => $this->id['form'],
				'version_id' => $version_id,
				'lang'       => 'it',
			]
		);
		if ( $with_children ) {
			$this->insert(
				'entry_values',
				[
					'entry_id' => $id,
					'field_id' => $this->id['email'],
					'value'    => 'a@example.com',
				]
			);
			$this->insert(
				'entry_notes',
				[
					'entry_id' => $id,
					'source'   => 'admin',
					'level'    => 'info',
					'message'  => 'Note',
				]
			);
		}
		return $id;
	}
}
