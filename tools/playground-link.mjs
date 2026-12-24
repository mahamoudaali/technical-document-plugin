#!/usr/bin/env node
/**
 * Prints a Playground link for a branch, tag or commit: node tools/playground-link.mjs demo/blueprint.json [ref]
 * The committed blueprints install the plugin from main. This puts another ref into a copy inside the link itself.
 */
import { readFileSync } from 'node:fs';
const [ file = 'blueprint.json', ref = 'main' ] = process.argv.slice( 2 );
const blueprint = JSON.parse( readFileSync( file, 'utf8' ), ( key, value ) => ( value?.resource === 'git:directory' ? { ...value, ref, refType: ref === 'main' ? 'branch' : /^[0-9a-f]{40}$/.test( ref ) ? 'commit' : 'branch' } : value ) );
console.log( 'https://playground.wordpress.net/#' + Buffer.from( JSON.stringify( blueprint ) ).toString( 'base64' ) );
