<?php

use Magrathea\Tests\TestsHelper;

/**
 * The functions of `src/_Functions*.php` live in the `Magrathea` namespace. Called unqualified from any
 * other namespace (the global one of a view, or `Magrathea\Admin`), the name falls back to a global
 * function, which doesn't exist: the file must `use function Magrathea\<fn>;` or call `\Magrathea\<fn>()`.
 * The admin's Version page called `now()` without the import and crashed with
 * "Call to undefined function now()".
 */
class functionImportsTest extends \PHPUnit\Framework\TestCase {

	function testMagratheaFunctionsAreImported() {
		TestsHelper::Print("testing every call to a Magrathea function outside the Magrathea namespace is imported...");
		$src = realpath(__DIR__."/../../");
		$functions = $this->MagratheaFunctions($src);
		$this->assertArrayHasKey("now", $functions);
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
		$checked = 0;
		$found = [];
		foreach($files as $file) {
			if($file->getExtension() !== "php") continue;
			$checked++;
			foreach($this->UnresolvedCalls(file_get_contents($file->getPathname()), $functions) as [$line, $name]) {
				$found[] = substr($file->getPathname(), strlen($src) + 1).":".$line." ".$name;
			}
		}
		sort($found);
		$this->assertGreaterThan(100, $checked);
		$this->assertSame([], $found, "add `use function Magrathea\\<fn>;` to these files");
	}

	/**
	 * The scanner itself, on code that `src/` doesn't have (yet): aliases, grouped and mixed imports,
	 * several namespaces in one file, case, and names that aren't calls.
	 */
	function testScannerResolvesImports() {
		TestsHelper::Print("testing the function import scanner on aliases, grouped imports and non-calls...");
		$functions = ["now" => "now", "p_r" => "p_r", "debug" => "Debug", "info" => "Info"];
		$cases = [
			"global, not imported" =>
				["<?php\nnow();", [[2, "now"]]],
			"Magrathea namespace" =>
				["<?php\nnamespace Magrathea;\nnow();", []],
			"sub-namespace doesn't resolve" =>
				["<?php\nnamespace Magrathea\\Admin;\nnow();", [[3, "now"]]],
			"sub-namespace, imported" =>
				["<?php\nnamespace Magrathea\\Admin;\nuse function Magrathea\\now;\nnow();", []],
			"case-insensitive" =>
				["<?php\nuse function MAGRATHEA\\info;\nINFO(1);", []],
			"list, leading backslash" =>
				["<?php\nuse function \\Magrathea\\now, Magrathea\\p_r;\nnow(); p_r(1);", []],
			"alias: only the alias is imported" =>
				["<?php\nuse function Magrathea\\p_r as pr;\npr(1);\np_r(1);", [[4, "p_r"]]],
			"group with alias" =>
				["<?php\nuse function Magrathea\\{now, p_r as pr,};\nnow(); pr(1);\np_r(1);", [[4, "p_r"]]],
			"mixed group" =>
				["<?php\nuse Magrathea\\{Debugger, function Debug, const X};\nDebug(1);\nInfo(1);", [[4, "Info"]]],
			"imported from another namespace" =>
				["<?php\nuse function Other\\now;\nnow();", [[3, "now"]]],
			"class import of the same name" =>
				["<?php\nuse Magrathea\\Info;\nInfo(1);", [[3, "Info"]]],
			"not calls" =>
				["<?php\n\$x->Debug(); \$x?->Info(); Debugger::Debug(); new Info(); function Debug() {}\n\\Magrathea\\now();", []],
			"closure and trait use" =>
				["<?php\nclass A { use T { now as protected; } }\n\$f = function() use (\$x) { return now(); };", [[3, "now"]]],
			"imports reset per namespace block" =>
				["<?php\nnamespace A { use function Magrathea\\now; now(); }\nnamespace B { now(); }", [[3, "now"]]],
		];
		foreach($cases as $label => [$code, $expected]) {
			$this->assertSame($expected, $this->UnresolvedCalls($code, $functions), $label);
		}
	}

	/**
	 * The functions declared in `src/_Functions*.php`, as [lowercase name => name].
	 */
	private function MagratheaFunctions(string $src): array {
		$files = array_map("realpath", glob($src."/_Functions*.php"));
		$functions = [];
		foreach(get_defined_functions()["user"] as $name) {
			$fn = new \ReflectionFunction($name);
			if(!in_array($fn->getFileName(), $files, true)) continue;
			$this->assertSame("Magrathea", $fn->getNamespaceName(), $fn->getName()."()");
			$functions[strtolower($fn->getShortName())] = $fn->getShortName();
		}
		return $functions;
	}

	/**
	 * The calls to `$functions` in `$code` that don't resolve to `Magrathea\<fn>`: a bare name followed by `(`,
	 * outside namespace `Magrathea`, not imported with `use function`. A fully qualified call is a single
	 * `T_NAME_FULLY_QUALIFIED` token, so it's never seen as a bare name.
	 * @param 	string 	$code 		PHP source
	 * @param 	array 	$functions 	[lowercase name => name]
	 * @return 	array 				[[line, name as written], …]
	 */
	private function UnresolvedCalls(string $code, array $functions): array {
		$ignored = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
		$tokens = array_values(array_filter(token_get_all($code), fn($t) => !is_array($t) || !in_array($t[0], $ignored, true)));
		$notCalls = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW];
		$namespace = "";
		$imports = [];
		$found = [];
		foreach($tokens as $i => $t) {
			if(!is_array($t)) continue;
			if($t[0] === T_NAMESPACE) {
				$next = $tokens[$i + 1] ?? null;
				$namespace = $this->Is($next, T_STRING) || $this->Is($next, T_NAME_QUALIFIED) ? $next[1] : "";
				$imports = [];
				continue;
			}
			if($t[0] === T_USE) {
				$imports = array_merge($imports, $this->FunctionImports($tokens, $i + 1));
				continue;
			}
			if($t[0] !== T_STRING) continue;
			$lower = strtolower($t[1]);
			if(!isset($functions[$lower]) || ($tokens[$i + 1] ?? null) !== "(") continue;
			$previous = $tokens[$i - 1] ?? null;
			if(is_array($previous) && in_array($previous[0], $notCalls, true)) continue;
			if(strcasecmp($namespace, "Magrathea") === 0) continue;
			if(strcasecmp($imports[$lower] ?? "", "Magrathea\\".$functions[$lower]) === 0) continue;
			$found[] = [$t[2], $t[1]];
		}
		return $found;
	}

	/**
	 * The function imports of the `use` statement whose first token is `$tokens[$i]`, as
	 * [lowercase alias => imported name]. Class and const imports, a closure's `use (…)` and a trait `use`
	 * give none.
	 */
	private function FunctionImports(array $tokens, int $i): array {
		$names = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
		$kind = $this->Kind($tokens, $i, T_CLASS);
		$imports = [];
		while(is_array($tokens[$i] ?? null) && in_array($tokens[$i][0], $names, true)) {
			$name = ltrim($tokens[$i++][1], "\\");
			if($this->Is($tokens[$i] ?? null, T_NS_SEPARATOR) && ($tokens[$i + 1] ?? null) === "{") {
				// Prefix\{a, function b as c, const D}
				$i += 2;
				while(is_array($tokens[$i] ?? null)) {
					$itemKind = $this->Kind($tokens, $i, $kind);
					$item = $name."\\".$tokens[$i++][1];
					$alias = $this->Alias($tokens, $i, $item);
					if($itemKind === T_FUNCTION) $imports[strtolower($alias)] = $item;
					if(($tokens[$i] ?? null) === ",") $i++;
				}
				$i++;
			} else {
				$alias = $this->Alias($tokens, $i, $name);
				if($kind === T_FUNCTION) $imports[strtolower($alias)] = $name;
			}
			if(($tokens[$i] ?? null) !== ",") break;
			$i++;
		}
		return $imports;
	}

	/** `function` or `const` at `$tokens[$i]` (and steps over it), else `$default`. */
	private function Kind(array $tokens, int &$i, int $default): int {
		foreach([T_FUNCTION, T_CONST] as $kind) {
			if($this->Is($tokens[$i] ?? null, $kind)) {
				$i++;
				return $kind;
			}
		}
		return $default;
	}

	/** The `as` alias at `$tokens[$i]` (and steps over it), else the imported name's last segment. */
	private function Alias(array $tokens, int &$i, string $name): string {
		if($this->Is($tokens[$i] ?? null, T_AS) && $this->Is($tokens[$i + 1] ?? null, T_STRING)) {
			$i += 2;
			return $tokens[$i - 1][1];
		}
		$parts = explode("\\", $name);
		return end($parts);
	}

	private function Is($token, int $type): bool {
		return is_array($token) && $token[0] === $type;
	}

}
